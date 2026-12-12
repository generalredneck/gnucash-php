<?php

namespace App\Livewire;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Write\AccountValidator;
use App\Gnucash\Write\AccountWriter;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Add and edit accounts. Opened as /accounts/manage, /accounts/manage?new=<parent guid or 1>, or ?edit=<guid>.
 * Saving reloads the whole page (so the sidebar tree, drawn per page load, shows the change).
 */
#[Layout('layouts.app')]
class AccountManager extends Component
{
    /** null = just the list; 'new' = the add form; 'edit' = editing $guid. */
    #[Locked]
    public ?string $mode = null;

    #[Locked]
    public string $guid = '';

    /** Fingerprint of the account as the form opened; sent back so a change made elsewhere is noticed. */
    #[Locked]
    public string $token = '';

    /** @var array<string,mixed> parent, type, name, code, description, placeholder, hidden */
    public array $form = [];

    /** @var array<string,string> */
    public array $formErrors = [];

    public ?string $failure = null;

    public function mount(): void
    {
        // Query values can be arrays (?edit[]=x); only plain strings mean anything here.
        $edit = request()->query('edit');
        $new = request()->query('new');
        if (is_string($edit) && $edit !== '') {
            $this->startEdit($edit);
        } elseif (is_string($new)) {
            $this->startNew($new);
        }
    }

    private function writer(): AccountWriter
    {
        return app(AccountWriter::class);
    }

    /** @return array<string,AccountNode> */
    private function nodes(): array
    {
        return app(AccountTree::class)->load();
    }

    private function reset_(): void
    {
        $this->formErrors = [];
        $this->failure = null;
    }

    public function startNew(string $parent = ''): void
    {
        $this->reset_();
        if (($reason = $this->writer()->unavailableReason()) !== null) {
            $this->failure = $reason;

            return;
        }
        $parentNode = $this->nodes()[$parent] ?? null;
        $this->mode = 'new';
        $this->guid = '';
        $this->token = '';
        $this->form = [
            'parent' => $parentNode?->guid ?? '',
            'type' => $parentNode !== null && in_array($parentNode->type, AccountType::creatable(), true) ? $parentNode->type->value : '',
            'name' => '', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => false,
        ];
    }

    public function startEdit(string $guid): void
    {
        $this->reset_();
        if (($reason = $this->writer()->unavailableReason()) !== null) {
            $this->failure = $reason;

            return;
        }
        $node = $this->nodes()[$guid] ?? null;
        if ($node === null) {
            $this->failure = 'That account no longer exists.';

            return;
        }
        $row = \Illuminate\Support\Facades\DB::connection('gnucash')->table('accounts')->where('guid', $guid)->first(['code', 'description']);
        $this->mode = 'edit';
        $this->guid = $guid;
        $this->token = $this->writer()->fingerprint($guid);
        $this->form = [
            'name' => $node->name, 'code' => (string) ($row->code ?? ''), 'description' => (string) ($row->description ?? ''),
            'placeholder' => $node->placeholder, 'hidden' => $node->hidden,
        ];
    }

    public function cancel(): void
    {
        $this->reset_();
        $this->mode = null;
        $this->guid = '';
        $this->token = '';
        $this->form = [];
    }

    /** Picking a parent narrows the type menu to what GnuCash allows there, and defaults to the parent's own type. */
    public function updatedFormParent(mixed $value): void
    {
        if ($this->mode !== 'new') {
            return;
        }
        $parent = $this->nodes()[is_string($value) ? $value : ''] ?? null;
        $allowed = array_map(fn (AccountType $t) => $t->value, $this->allowedTypes($parent));
        $current = is_string($this->form['type'] ?? null) ? $this->form['type'] : '';
        if (! in_array($current, $allowed, true)) {
            $this->form['type'] = $parent !== null && in_array($parent->type->value, $allowed, true) ? $parent->type->value : '';
        }
    }

    /** @return list<AccountType> the types a new account may have under $parent (null = top level) */
    public function allowedTypes(?AccountNode $parent): array
    {
        return array_values(array_filter(
            AccountType::creatable(),
            fn (AccountType $t) => $parent === null || in_array($parent->type, $t->parentTypes(), true),
        ));
    }

    public function save(): void
    {
        if ($this->mode === null) {
            return;
        }
        $this->reset_();
        try {
            if ($this->mode === 'new') {
                $guid = $this->writer()->create($this->form);
                $full = ($this->nodes()[$guid] ?? null)?->fullname ?? (string) ($this->form['name'] ?? '');
                session()->flash('account_notice', "Account created: {$full}.");
            } else {
                $this->writer()->update($this->guid, $this->token, $this->form);
                $full = ($this->nodes()[$this->guid] ?? null)?->fullname ?? (string) ($this->form['name'] ?? '');
                session()->flash('account_notice', "Account updated: {$full}.");
            }
            $this->redirectRoute('accounts.manage');
        } catch (WriteRejected $e) {
            $this->failure = $e->errors['_'] ?? null;
            $this->formErrors = array_diff_key($e->errors, ['_' => 1]);
        } catch (BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Saving account failed', ['exception' => $e]);
            $this->failure = 'Could not save the account; nothing was changed. See storage/logs for details.';
        }
    }

    public function render()
    {
        $nodes = $this->nodes();
        // The browser can send any shape of value for these; show only what is plain text or a plain flag.
        $safe = array_map(fn ($v) => is_scalar($v) ? $v : '', $this->form);
        $parentKey = $safe['parent'] ?? '';
        $parent = $this->mode === 'new' && is_string($parentKey) ? ($nodes[$parentKey] ?? null) : null;

        return view('livewire.account-manager', [
            'safe' => $safe,
            'nodes' => $nodes,
            'editing' => $this->mode === 'edit' ? ($nodes[$this->guid] ?? null) : null,
            'parentNode' => $parent,
            'types' => $this->mode === 'new' ? $this->allowedTypes($parent) : [],
            'unavailable' => $this->writer()->unavailableReason(),
            'maxName' => AccountValidator::MAX_NAME,
        ]);
    }
}
