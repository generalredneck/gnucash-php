@php
    $writable = $unavailable === null;
    $f = $safe + ['parent' => '', 'type' => '', 'name' => '', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => false];
    $err = fn (string $k) => $formErrors[$k] ?? null;
@endphp
<div class="accounts-page">
    <header class="reg-head">
        <div>
            <h1>Accounts</h1>
            <div class="muted small">Add accounts, rename them, and hide them or mark them as placeholders.
                Moving an account, changing its type or deleting it is done in GnuCash.</div>
        </div>
        <div class="reg-actions">
            @if ($writable)
                <button type="button" class="primary" wire:click="startNew('')">＋ New account</button>
            @endif
        </div>
    </header>

    @if (session('account_notice'))<div class="banner ok" role="status">{{ session('account_notice') }}</div>@endif
    @if ($failure)<div class="banner err" role="alert">{{ $failure }}</div>@endif
    @if (! $writable)<div class="muted small" style="margin-bottom:8px">Read-only: {{ $unavailable }}</div>@endif

    @if ($mode !== null && $writable)
        <form class="acct-form" wire:submit.prevent="save" x-data x-init="$nextTick(() => $el.querySelector('[data-first]')?.focus())"
              {{-- On the window, not the form: the submit button disables while saving, which drops focus out of the form. --}}
              @keydown.escape.window="$wire.cancel()">
            <h2>
                @if ($mode === 'new') New account @else Edit {{ $editing?->fullname }} @endif
            </h2>

            @if ($mode === 'edit' && $editing)
                <p class="muted small">
                    {{ $editing->type->label() }}
                    @if ($editing->parentGuid && isset($nodes[$editing->parentGuid])) · under {{ $nodes[$editing->parentGuid]->fullname }} @else · top level @endif
                    · {{ $editing->splitCount }} transaction{{ $editing->splitCount === 1 ? '' : 's' }}.
                    The type, parent and currency can only be changed in GnuCash.
                </p>
            @endif

            <div class="acct-grid">
                @if ($mode === 'new')
                    <label><span class="lbl">Parent</span>
                        <select wire:model.live="form.parent" @class(['err' => $err('parent')]) aria-label="Parent account">
                            <option value="">— Top level —</option>
                            @foreach ($nodes as $n)
                                <option value="{{ $n->guid }}" @selected($f['parent'] === $n->guid)>{{ str_repeat('· ', $n->depth) }}{{ $n->name }}@if($n->placeholder) (placeholder)@endif</option>
                            @endforeach
                        </select>
                        @if ($err('parent'))<span class="field-err">{{ $err('parent') }}</span>@endif
                    </label>
                    <label><span class="lbl">Type</span>
                        <select wire:model="form.type" @class(['err' => $err('type')]) aria-label="Account type">
                            <option value="">Choose a type…</option>
                            @foreach ($types as $t)
                                <option value="{{ $t->value }}" @selected($f['type'] === $t->value)>{{ $t->label() }}</option>
                            @endforeach
                        </select>
                        @if ($err('type'))<span class="field-err">{{ $err('type') }}</span>@endif
                    </label>
                @endif

                <label><span class="lbl">Name</span>
                    <input type="text" wire:model="form.name" maxlength="{{ $maxName }}" data-first autocomplete="off"
                           @class(['err' => $err('name')]) aria-label="Account name">
                    @if ($err('name'))<span class="field-err">{{ $err('name') }}</span>@endif
                </label>
                <label><span class="lbl">Code <span class="muted small">(optional)</span></span>
                    <input type="text" wire:model="form.code" maxlength="100" autocomplete="off" @class(['err' => $err('code')]) aria-label="Account code">
                    @if ($err('code'))<span class="field-err">{{ $err('code') }}</span>@endif
                </label>
                <label class="wide"><span class="lbl">Description <span class="muted small">(optional)</span></span>
                    <input type="text" wire:model="form.description" maxlength="500" autocomplete="off" @class(['err' => $err('description')]) aria-label="Description">
                    @if ($err('description'))<span class="field-err">{{ $err('description') }}</span>@endif
                </label>

                <div class="checks wide">
                    <label title="A placeholder is a heading: it groups sub-accounts and cannot hold transactions itself.">
                        <input type="checkbox" wire:model="form.placeholder" aria-label="Placeholder"
                               @disabled($mode === 'edit' && $editing && ! $editing->placeholder && $editing->splitCount > 0)>
                        Placeholder <span class="muted small">(groups sub-accounts; holds no transactions)</span>
                    </label>
                    <label title="A hidden account is left out of the sidebar unless you ask to see hidden accounts.">
                        <input type="checkbox" wire:model="form.hidden" aria-label="Hidden"> Hidden
                    </label>
                    @if ($err('placeholder'))<span class="field-err">{{ $err('placeholder') }}</span>@endif
                </div>
            </div>

            @if ($mode === 'new')
                {{-- Drawn in the browser: the Name field is only sent to the server on submit, so the server cannot know what is being typed. --}}
                <p class="small acct-preview" x-data x-show="String($wire.form.name ?? '').trim() !== ''" x-cloak>
                    Will create <strong x-text="@js($parentNode ? $parentNode->fullname.':' : '') + String($wire.form.name ?? '').trim()"></strong>
                </p>
            @endif

            <div class="acct-actions">
                <button type="submit" class="primary" wire:loading.attr="disabled">{{ $mode === 'new' ? 'Create account' : 'Save changes' }}</button>
                <button type="button" wire:click="cancel">Cancel</button>
            </div>
        </form>
    @endif

    <table class="acct-list">
        <thead><tr><th>Account</th><th>Type</th><th class="num">Transactions</th><th>Flags</th><th></th></tr></thead>
        <tbody>
        @foreach ($nodes as $n)
            <tr wire:key="acct-{{ $n->guid }}" @class(['is-hidden' => $n->hidden, 'is-editing' => $mode === 'edit' && $guid === $n->guid])>
                <td style="padding-left: {{ 8 + $n->depth * 20 }}px">
                    <a href="{{ route('accounts.show', $n->guid) }}" @class(['group' => $n->placeholder])>{{ $n->name }}</a>
                </td>
                <td class="muted">{{ $n->type->label() }}</td>
                <td class="num">{{ $n->splitCount ?: '' }}</td>
                <td class="small">
                    @if ($n->placeholder)<span class="chip">placeholder</span>@endif
                    @if ($n->hidden)<span class="chip">hidden</span>@endif
                </td>
                <td class="acct-row-actions">
                    @if ($writable)
                        <button type="button" wire:click="startEdit('{{ $n->guid }}')" title="Rename, describe, hide or mark as placeholder" aria-label="Edit {{ $n->fullname }}">✎ Edit</button>
                        <button type="button" wire:click="startNew('{{ $n->guid }}')" title="Add an account under {{ $n->fullname }}" aria-label="Add a sub-account under {{ $n->fullname }}">＋ Sub-account</button>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
