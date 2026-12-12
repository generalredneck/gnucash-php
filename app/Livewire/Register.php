<?php

namespace App\Livewire;

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\Register as RegisterData;
use App\Gnucash\Services\RegisterRow;
use App\Gnucash\Services\RegisterService;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class Register extends Component
{
    public const PER_PAGE = 100;

    #[Locked]
    public string $guid = '';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** '' = all, otherwise a reconcile state: n (not cleared), c (cleared), y (reconciled) */
    #[Url]
    public string $state = '';

    /** 'desc' = newest first (default), 'asc' = oldest first */
    #[Url]
    public string $order = 'desc';

    #[Url]
    public int $page = 1;

    /** null = not editing; 'new' = the add row; otherwise the guid of the split being edited. */
    #[Locked]
    public ?string $editing = null;

    /** @var array<string,string> date, num, payee, category, memo, debit, credit */
    public array $form = [];

    /** Fingerprint of the transaction when the editor opened (detects changes made elsewhere). */
    #[Locked]
    public string $token = '';

    /** @var array<string,string> */
    public array $formErrors = [];

    public ?string $notice = null;

    public ?string $failure = null;

    public function mount(string $guid): void
    {
        $this->guid = $guid;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'from', 'to', 'state', 'order'], true)) {
            $this->page = 1;
        }
    }

    public function goToPage(int $page): void
    {
        $this->page = max(1, $page);
    }

    // ------------------------------------------------------------------ editing

    private function writer(): TransactionWriter
    {
        return app(TransactionWriter::class);
    }

    private function blankForm(string $today = ''): array
    {
        return ['date' => $today, 'num' => '', 'payee' => '', 'category' => '', 'memo' => '', 'debit' => '', 'credit' => ''];
    }

    private function resetMessages(): void
    {
        $this->formErrors = [];
        $this->notice = null;
        $this->failure = null;
    }

    /** @param string $today the browser's local date (Y-m-d), so "today" is the user's today */
    public function startNew(string $today = ''): void
    {
        $this->resetMessages();
        if (($reason = $this->writer()->unavailableReason()) !== null) {
            $this->failure = $reason;

            return;
        }
        $valid = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        $this->form = $this->blankForm($valid && $valid->format('Y-m-d') === $today ? $today : gmdate('Y-m-d'));
        $this->editing = 'new';
        $this->token = '';
    }

    public function startEdit(string $splitGuid, RegisterService $service): void
    {
        $this->resetMessages();
        if (($reason = $this->writer()->unavailableReason()) !== null) {
            $this->failure = $reason;

            return;
        }
        $register = $service->forAccount($this->guid);
        $row = collect($register?->rows ?? [])->first(fn (RegisterRow $r) => $r->splitGuid === $splitGuid);
        if ($row === null) {
            $this->failure = 'That transaction is no longer in this account. Reload the page.';

            return;
        }
        if ($row->isSplit || $row->category === '') {
            $this->failure = 'Split transactions cannot be edited here. Use GnuCash.';

            return;
        }
        if ($row->reconcile === 'y') {
            $this->failure = 'Reconciled transactions can only be changed in GnuCash.';

            return;
        }
        $scale = $register->account->scale;
        $this->form = [
            'date' => $row->date, 'num' => $row->num, 'payee' => $row->description,
            'category' => $row->category, 'memo' => $row->memo,
            'debit' => $row->debit()?->toDecimal(null, $scale) ?? '',
            'credit' => $row->credit()?->toDecimal(null, $scale) ?? '',
        ];
        $this->token = $this->writer()->fingerprint($row->txGuid);
        $this->editing = $splitGuid;
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->form = [];
        $this->resetMessages();
    }

    public function save(): void
    {
        if ($this->editing === null) {
            return;
        }
        $this->formErrors = [];
        $this->failure = null;
        try {
            if ($this->editing === 'new') {
                $this->writer()->create($this->guid, $this->form);
                $this->notice = 'Transaction added.';
            } else {
                $this->writer()->update($this->editing, $this->token, $this->form);
                $this->notice = 'Transaction updated.';
            }
            $this->editing = null;
            $this->form = [];
        } catch (WriteRejected $e) {
            $this->formErrors = $e->errors;
        } catch (BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Saving transaction failed', ['exception' => $e]);
            $this->failure = 'Could not save the transaction; nothing was changed. See storage/logs for details.';
        }
    }

    public function delete(string $txGuid, string $token): void
    {
        $this->resetMessages();
        $this->editing = null;
        try {
            $this->writer()->delete($txGuid, $token);
            $this->notice = 'Transaction deleted.';
        } catch (WriteRejected $e) {
            $this->failure = $e->getMessage();
        } catch (BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Deleting transaction failed', ['exception' => $e]);
            $this->failure = 'Could not delete the transaction; nothing was changed. See storage/logs for details.';
        }
    }

    public function toggleCleared(string $splitGuid, string $currentState): void
    {
        $this->resetMessages();
        try {
            $this->writer()->setCleared($splitGuid, $currentState !== 'c');
        } catch (WriteRejected|BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Toggling cleared failed', ['exception' => $e]);
            $this->failure = 'Could not change the cleared state; nothing was changed.';
        }
    }

    /** When a known payee is typed, pre-fill category and amount from its most recent use in this account. */
    public function suggest(): void
    {
        $payee = trim($this->form['payee'] ?? '');
        if ($this->editing !== 'new' || $payee === '' || ($this->form['category'] ?? '') !== '') {
            return;
        }
        $db = DB::connection('gnucash');
        $own = $db->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->where('s.account_guid', $this->guid)->where('t.description', $payee)
            ->orderByDesc('t.post_date')->orderByDesc('t.enter_date')->limit(1)
            ->first(['s.tx_guid', 's.quantity_num', 's.quantity_denom', 's.memo']);
        if ($own === null) {
            return;
        }
        $others = $db->table('splits')->where('tx_guid', $own->tx_guid)->where('account_guid', '!=', $this->guid)->get(['account_guid']);
        if ($others->count() !== 1) {
            return;
        }
        $nodes = app(AccountTree::class)->load();
        $category = $nodes[$others[0]->account_guid] ?? null;
        if ($category === null || $category->placeholder) {
            return;
        }
        $this->form['category'] = $category->fullname;
        if (($this->form['debit'] ?? '') === '' && ($this->form['credit'] ?? '') === '') {
            $qty = new \App\Gnucash\Support\Amount((int) $own->quantity_num, (int) $own->quantity_denom);
            $scale = $nodes[$this->guid]->scale;
            $this->form[$qty->isNegative() ? 'credit' : 'debit'] = $qty->abs()->toDecimal(null, $scale);
        }
        if (($this->form['memo'] ?? '') === '' && $own->memo !== '') {
            $this->form['memo'] = $own->memo;
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'from', 'to', 'state');
        $this->page = 1;
    }

    /** @return list<RegisterRow> */
    private function filter(RegisterData $register): array
    {
        $needle = mb_strtolower(trim($this->search));
        $state = in_array($this->state, ['n', 'c', 'y'], true) ? $this->state : '';

        return array_values(array_filter($register->rows, function (RegisterRow $r) use ($needle, $state) {
            if ($this->from !== '' && $r->date < $this->from) {
                return false;
            }
            if ($this->to !== '' && $r->date > $this->to) {
                return false;
            }
            if ($state !== '' && $r->reconcile !== $state) {
                return false;
            }
            if ($needle === '') {
                return true;
            }
            $haystack = mb_strtolower(implode("\n", [
                $r->description, $r->memo, $r->category, $r->num, (string) $r->attachment,
                $r->quantity->abs()->toDecimal(2),
            ]));

            return str_contains($haystack, $needle);
        }));
    }

    public function render(AccountTree $tree, RegisterService $service)
    {
        $nodes = $tree->load();
        $register = $service->forAccount($this->guid, $nodes);
        abort_if($register === null, 404);

        $rows = $this->filter($register);
        if ($this->order !== 'asc') {
            $rows = array_reverse($rows);
        }

        $total = count($rows);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $this->page), $pages);

        $writer = $this->writer();
        $unavailable = $writer->unavailableReason();
        $pageRows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $tokens = [];
        if ($unavailable === null) {
            foreach ($pageRows as $r) {
                $tokens[$r->txGuid] = $writer->fingerprint($r->txGuid);
            }
        }
        $categories = $payees = [];
        if ($this->editing !== null) {
            $categories = array_values(array_map(fn ($n) => $n->fullname, array_filter($nodes, fn ($n) => ! $n->placeholder)));
            $payees = DB::connection('gnucash')->table('transactions')->selectRaw('description, count(*) as c')
                ->where('description', '!=', '')->groupBy('description')->orderByDesc('c')->limit(800)->pluck('description')->all();
        }

        return view('livewire.register', [
            'writable' => $unavailable === null,
            'unavailable' => $unavailable,
            'tokens' => $tokens,
            'categories' => $categories,
            'payees' => $payees,
            'register' => $register,
            'account' => $register->account,
            'rows' => $pageRows,
            'total' => $total,
            'allCount' => count($register->rows),
            // Not named "page": a public property of that name would override this clamped value in the view.
            'currentPage' => $page,
            'lastPage' => $pages,
            'perPage' => self::PER_PAGE,
            'labels' => $register->account->type->columnLabels(),
            'filtered' => $this->search !== '' || $this->from !== '' || $this->to !== '' || $this->state !== '',
        ]);
    }
}
