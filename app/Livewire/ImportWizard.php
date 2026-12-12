<?php

namespace App\Livewire;

use App\Gnucash\Import\CsvReader;
use App\Gnucash\Import\ImportFiles;
use App\Gnucash\Import\ImportMapping;
use App\Gnucash\Import\ImportPlanner;
use App\Gnucash\Import\MappingGuesser;
use App\Gnucash\Import\PresetStore;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Review an uploaded CSV before it is imported: first say how to read the file (step "map"), then look over every
 * line and what will be done with it (step "review"). Nothing is written until "Import" is pressed, and then all of
 * it is written as one all-or-nothing change.
 *
 * The plan is rebuilt from the uploaded file on each request rather than kept in the page, so the browser never
 * holds (or can alter) amounts, dates or ids: it can only choose an action and a category per line.
 */
#[Layout('layouts.app')]
class ImportWizard extends Component
{
    public const PER_PAGE = 100;

    #[Locked]
    public string $token = '';

    /** The account the lines are imported into: chosen on the first page, as in GnuCash, and checked wherever it is used. */
    public string $accountGuid = '';

    /** 'map' or 'review' */
    public string $step = 'map';

    /** @var array<string,mixed> an ImportMapping as an array (roles, skipTop, dateFormat, ...) */
    public array $map = [];

    /** auto | comma | semicolon | tab | pipe */
    public string $delim = 'auto';

    /** @var array<int,array{action?:string,category?:string}> the user's choices per line index */
    public array $edits = [];

    public string $presetName = '';

    public string $bulkCategory = '';

    public string $show = 'all';

    public int $pageNo = 1;

    public ?string $failure = null;

    /** @var array<int,string> */
    public array $rowErrors = [];

    public ?string $notice = null;

    private const DELIMS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];

    public function mount(string $token, ImportFiles $files): void
    {
        $f = $files->load($token);
        abort_if($f === null, 404, 'That upload has expired. Start the import again.');
        $this->token = $token;

        try {
            $guess = CsvReader::read($f['bytes']);
            $mapping = MappingGuesser::guess($guess['records'], $guess['delimiter']);
        } catch (WriteRejected $e) {
            $mapping = new ImportMapping;
            $this->failure = implode(' ', $e->errors);
        }
        $this->loadMapping($mapping);
    }

    private function loadMapping(ImportMapping $m): void
    {
        $this->map = $m->toArray();
        $this->delim = array_search($m->delimiter, self::DELIMS, true) ?: 'auto';
    }

    private function mapping(): ImportMapping
    {
        $a = $this->map;
        $a['delimiter'] = self::DELIMS[$this->delim] ?? null;

        return ImportMapping::fromArray($a);
    }

    private function writer(): TransactionWriter
    {
        return app(TransactionWriter::class);
    }

    /** Picks a saved setting, as GnuCash's "Load and Save Settings" box does: the layout and, if it knows one, the account. */
    public function applyPreset(string $name): void
    {
        $m = app(PresetStore::class)->get($name);
        if ($m === null) {
            $this->presetName = '';

            return;
        }
        $this->presetName = $name;
        $this->loadMapping($m);
        $this->failure = null;
        $tree = app(AccountTree::class)->load();
        $usable = fn (?string $g) => $g !== null && isset($tree[$g]) && ! $tree[$g]->placeholder;
        if ($usable($m->accountGuid)) {
            $this->accountGuid = $m->accountGuid;
        } elseif ($m->accountName !== null) {
            foreach ($tree as $n) {
                if (! $n->placeholder && $n->fullname === $m->accountName) {
                    $this->accountGuid = $n->guid;
                    break;
                }
            }
        }
    }

    public function preview(): void
    {
        $this->failure = null;
        $problems = $this->mapping()->problems();
        if (! $this->accountUsable()) {
            array_unshift($problems, 'Choose the account the lines are imported into.');
        }
        if ($problems !== []) {
            $this->failure = implode(' ', $problems);

            return;
        }
        $this->map = $this->mapping()->toArray();
        $this->edits = [];
        $this->rowErrors = [];
        $this->pageNo = 1;
        $this->step = 'review';
    }

    private function accountUsable(): bool
    {
        $n = app(AccountTree::class)->load()[$this->accountGuid] ?? null;

        return $n !== null && ! $n->placeholder;
    }

    public function editMapping(): void
    {
        $this->step = 'map';
        $this->failure = null;
    }

    public function savePreset(): void
    {
        $this->failure = $this->notice = null;
        $name = trim($this->presetName);
        $m = $this->mapping();
        $m->name = $name;
        if ($this->accountUsable()) {
            $m->accountGuid = $this->accountGuid;
            $m->accountName = app(AccountTree::class)->load()[$this->accountGuid]->fullname;
        }
        try {
            app(PresetStore::class)->put($m);
            if ($this->accountUsable()) {
                app(PresetStore::class)->remember($this->accountGuid, $name);
            }
            $this->presetName = $name;
            $this->notice = "Saved the settings \"{$name}\". Pick them from \"Settings\" next time.";
        } catch (WriteRejected $e) {
            $this->failure = implode(' ', $e->errors);
        }
    }

    public function setShow(string $show): void
    {
        $this->show = in_array($show, ['all', 'new', 'review', 'imported', 'problems'], true) ? $show : 'all';
        $this->pageNo = 1;
    }

    public function goto(int $page): void
    {
        $this->pageNo = max(1, $page);
    }

    /** Give every line that will be added and has no category yet the category typed in the bulk box. */
    public function fillEmpty(): void
    {
        $cat = trim($this->bulkCategory);
        $plan = $this->safePlan($problem);
        if ($plan === null || $cat === '') {
            $this->failure = $cat === '' ? 'Type the category to use first.' : $problem;

            return;
        }
        $names = array_map(fn ($n) => $n->fullname, array_filter(app(AccountTree::class)->load(), fn ($n) => ! $n->placeholder));
        if (! in_array($cat, $names, true)) {
            $this->failure = '"'.$cat.'" is not an account in this book (use the full name, like Expenses:Office).';

            return;
        }
        $this->failure = null;
        // Every line that will be added and has no category: new ones, and possible duplicates being added anyway.
        foreach ($this->effective($plan['rows']) as $r) {
            if ($r['action'] === 'add' && trim((string) $r['category']) === '') {
                $this->edits[$r['i']]['category'] = $cat;
            }
        }
    }

    /** @return ?array<string,mixed> the plan, or null with $problem set */
    private function safePlan(?string &$problem = null): ?array
    {
        $f = app(ImportFiles::class)->load($this->token);
        if ($f === null) {
            $problem = 'That upload has expired. Start the import again.';

            return null;
        }
        if (! $this->accountUsable()) {
            $problem = 'Choose the account the lines are imported into.';

            return null;
        }
        try {
            return app(ImportPlanner::class)->plan($f['bytes'], $this->mapping(), $this->accountGuid);
        } catch (WriteRejected $e) {
            $problem = implode(' ', $e->errors);

            return null;
        }
    }

    /**
     * The rows with the user's choices applied. A choice is honoured only where it makes sense for the line:
     * "clear" needs a matched transaction; lines already imported or unreadable can only be skipped.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function effective(array $rows): array
    {
        foreach ($rows as &$r) {
            $e = $this->edits[$r['i']] ?? [];
            $allowed = match ($r['status']) {
                'new' => ['add', 'skip'],
                'match', 'maybe' => ['add', 'clear', 'skip'],
                default => ['skip'],
            };
            $want = is_string($e['action'] ?? null) ? $e['action'] : null;
            if ($want !== null && in_array($want, $allowed, true) && ($want !== 'clear' || ($r['match']['split'] ?? null) !== null)) {
                $r['action'] = $want;
            }
            if (is_string($e['category'] ?? null) && $r['action'] === 'add') {
                $r['category'] = trim($e['category']);
            }
            $r['split'] = $r['action'] === 'clear' ? ($r['match']['split'] ?? null) : null;
        }

        return $rows;
    }

    public function import(): void
    {
        $this->failure = $this->notice = null;
        $this->rowErrors = [];
        $plan = $this->safePlan($problem);
        if ($plan === null) {
            $this->failure = $problem;

            return;
        }
        $rows = $this->effective($plan['rows']);
        $send = array_values(array_filter($rows, fn ($r) => $r['action'] !== 'skip'));
        if ($send === []) {
            $this->failure = 'Nothing is selected to import.';

            return;
        }
        try {
            $r = $this->writer()->importRows($this->accountGuid, $send);
        } catch (WriteRejected $e) {
            foreach ($e->errors as $k => $msg) {
                if (preg_match('/^rows\.(\d+)$/', (string) $k, $m)) {
                    $this->rowErrors[(int) $m[1]] = $msg;
                }
            }
            $this->failure = count($this->rowErrors) > 0
                ? count($this->rowErrors).' line'.(count($this->rowErrors) === 1 ? ' needs' : 's need').' attention (marked below). Nothing was imported.'
                : implode(' ', $e->errors);
            $this->show = $this->rowErrors !== [] ? 'problems' : $this->show;
            $this->pageNo = 1;

            return;
        } catch (BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();

            return;
        } catch (\Throwable $e) {
            Log::error('CSV import failed', ['exception' => $e]);
            $this->failure = 'The import failed and the book was not changed. See storage/logs for details.';

            return;
        }

        if ($this->presetName !== '') {
            app(PresetStore::class)->remember($this->accountGuid, $this->presetName);
        }
        app(ImportFiles::class)->forget($this->token);
        $bits = [];
        if ($r['added'] > 0) {
            $bits[] = $r['added'].' transaction'.($r['added'] === 1 ? '' : 's').' added';
        }
        if ($r['cleared'] > 0) {
            $bits[] = $r['cleared'].' existing transaction'.($r['cleared'] === 1 ? '' : 's').' marked cleared';
        }
        if ($r['skipped'] > 0) {
            $bits[] = $r['skipped'].' already imported, left alone';
        }
        session()->flash('import_notice', 'Import finished: '.($bits === [] ? 'nothing to do' : implode(', ', $bits)).'.');
        $this->redirectRoute('accounts.show', ['guid' => $this->accountGuid]);
    }

    public function render()
    {
        $f = app(ImportFiles::class)->load($this->token);
        $tree = app(AccountTree::class)->load();
        $account = $tree[$this->accountGuid] ?? null;
        $mapping = $this->mapping();
        $forThisAccount = $account !== null && ! $account->placeholder ? app(PresetStore::class)->forAccount($this->accountGuid) : null;
        $data = [
            'account' => $account !== null && ! $account->placeholder ? $account : null, 'fileName' => $f['name'] ?? '', 'unavailable' => $this->writer()->unavailableReason(),
            'presets' => array_keys(app(PresetStore::class)->all()), 'roles' => ImportMapping::ROLES, 'mapping' => $mapping,
            'records' => [], 'width' => 0, 'plan' => null, 'rows' => [], 'counts' => [], 'toAdd' => 0, 'toClear' => 0,
            'lastPage' => 1, 'categories' => [], 'problem' => null, 'file' => null,
            'accounts' => array_values(array_filter($tree, fn ($n) => ! $n->placeholder)),
            'hint' => $forThisAccount !== null && $forThisAccount->name !== $this->presetName ? $forThisAccount->name : null,
        ];
        if ($f === null) {
            $data['problem'] = 'That upload has expired. Start the import again.';

            return view('livewire.import-wizard', $data);
        }

        if ($this->step === 'map') {
            try {
                $file = CsvReader::read($f['bytes'], $mapping->delimiter, $mapping->encoding);
                $data['file'] = $file;
                $data['records'] = array_slice($file['records'], 0, 14);
                foreach (array_slice($file['records'], 0, 100) as $r) {
                    $data['width'] = max($data['width'], count($r['cells']));
                }
            } catch (WriteRejected $e) {
                $data['problem'] = implode(' ', $e->errors);
            }

            return view('livewire.import-wizard', $data);
        }

        $plan = $this->safePlan($data['problem']);
        if ($plan === null) {
            return view('livewire.import-wizard', $data);
        }
        $rows = $this->effective($plan['rows']);
        $data['plan'] = $plan;
        $data['counts'] = $plan['counts'];
        $data['toAdd'] = count(array_filter($rows, fn ($r) => $r['action'] === 'add'));
        $data['toClear'] = count(array_filter($rows, fn ($r) => $r['action'] === 'clear'));
        $shown = array_values(array_filter($rows, fn ($r) => match ($this->show) {
            'new' => $r['status'] === 'new',
            'review' => in_array($r['status'], ['match', 'maybe'], true),
            'imported' => $r['status'] === 'imported',
            'problems' => in_array($r['status'], ['error', 'skipped'], true) || isset($this->rowErrors[$r['i']]),
            default => true,
        }));
        $data['lastPage'] = max(1, (int) ceil(count($shown) / self::PER_PAGE));
        $page = min(max(1, $this->pageNo), $data['lastPage']);
        $data['page'] = $page;
        $data['shownCount'] = count($shown);
        $data['rows'] = array_slice($shown, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        // Seed the page's category boxes with the suggested categories, so the inputs show them.
        foreach ($data['rows'] as $r) {
            if ($r['category'] !== '' && ! isset($this->edits[$r['i']]['category'])) {
                $this->edits[$r['i']]['category'] = $r['category'];
            }
        }
        $data['categories'] = array_values(array_map(fn ($n) => $n->fullname, array_filter($tree, fn ($n) => ! $n->placeholder && $n->guid !== $this->accountGuid)));

        return view('livewire.import-wizard', $data);
    }
}
