@php
    use App\Gnucash\Support\Money;
    $scale = $account->scale;
    $receipts = app(\App\Gnucash\Services\ReceiptResolver::class);
    $stateLabel = ['n' => '', 'c' => 'c', 'y' => 'R'];
    $stateTitle = ['n' => 'Not cleared', 'c' => 'Cleared', 'y' => 'Reconciled'];
@endphp
<div class="register">
    <header class="reg-head">
        <div>
            <h1>{{ $account->name }}</h1>
            <div class="muted small">{{ $account->fullname }} · {{ $account->type->value }}@if($account->placeholder) · placeholder @endif @if($account->hidden) · hidden @endif</div>
        </div>
        <div class="reg-actions">
            @if ($writable)
                <a class="btn-link" href="{{ route('accounts.manage', ['edit' => $account->guid]) }}" title="Rename, describe, hide or mark this account as a placeholder">✎ Account</a>
                <a class="btn-link" href="{{ route('accounts.manage', ['new' => $account->guid]) }}" title="Add an account under {{ $account->fullname }}">＋ Sub-account</a>
            @endif
            @if ($writable && ! $account->placeholder)
                <a class="btn-link" href="{{ route('reconcile', $account->guid) }}" title="Tick off the transactions on a statement and mark them reconciled">✓ Reconcile</a>
                <a class="btn-link" href="{{ route('import') }}" title="Import transactions from a bank or payment-processor CSV file">⇪ Import CSV</a>
                <button type="button" class="primary" x-data @click="$wire.startNew(new Date().toLocaleDateString('en-CA'))">＋ New transaction</button>
                <button type="button" x-data @click="$wire.startNewSplit(new Date().toLocaleDateString('en-CA'))" title="A transaction spread over three or more accounts">＋ New split transaction</button>
            @endif
        </div>
        <div class="reg-totals">
            <div><span class="muted small">Balance</span>
                @php($bal = $account->natural($register->balance))
                <span @class(['big', 'neg' => $bal->isNegative()])>{{ Money::format($bal, $scale) }}</span></div>
            <div><span class="muted small">Cleared</span>
                @php($clr = $account->natural($register->clearedBalance))
                <span @class(['big', 'neg' => $clr->isNegative()])>{{ Money::format($clr, $scale) }}</span></div>
        </div>
    </header>

    @if (session('reconcile_notice'))<div class="banner ok" role="status">{{ session('reconcile_notice') }}</div>@endif
    @if (session('import_notice'))<div class="banner ok" role="status">{{ session('import_notice') }}</div>@endif
    @if (session('receipt_notice'))<div class="banner ok" role="status">{{ session('receipt_notice') }}</div>@endif
    @if ($tooLarge = \App\Http\Controllers\ReceiptUploadController::problemFromQuery())<div class="banner err" role="alert">{{ $tooLarge }}</div>@endif
    @if (session('receipt_error'))<div class="banner err" role="alert">{{ session('receipt_error') }}</div>@endif
    @if ($notice)<div class="banner ok" role="status">{{ $notice }}</div>@endif
    @if ($failure)<div class="banner err" role="alert">{{ $failure }}</div>@endif
    @if (! $writable && $unavailable)<div class="muted small" style="margin-bottom:8px">Read-only: {{ $unavailable }}</div>@endif

    <form class="filters" wire:submit.prevent>
        <input type="search" wire:model.live.debounce.250ms="search" placeholder="Search payee, memo, category, amount…" aria-label="Search">
        <label>From <input type="date" wire:model.live="from"></label>
        <label>To <input type="date" wire:model.live="to"></label>
        <select wire:model.live="state" aria-label="Cleared state">
            <option value="">All states</option>
            <option value="n">Not cleared</option>
            <option value="c">Cleared</option>
            <option value="y">Reconciled</option>
        </select>
        <select wire:model.live="order" aria-label="Sort order">
            <option value="desc">Newest first</option>
            <option value="asc">Oldest first</option>
        </select>
        @if ($filtered)<button type="button" wire:click="clearFilters" class="link">Clear filters</button>@endif
    </form>

    <div class="table-wrap">
    <table class="grid reg">
        <thead>
        <tr>
            <th>Date</th><th>Num</th><th>Payee</th><th>Category</th>
            <th class="c" title="Cleared state">R</th>
            <th class="num">{{ $labels[0] }}</th><th class="num">{{ $labels[1] }}</th>
            <th class="num">Balance</th><th class="c" title="Receipt">📎</th>@if ($writable)<th></th>@endif
        </tr>
        </thead>
        @if ($editing === 'new')
            <tbody wire:key="new-row">@include($splitMode ? 'livewire.partials.split-editor' : 'livewire.partials.edit-row')</tbody>
        @endif
        @forelse ($rows as $row)
            <tbody x-data="{ open: false }" wire:key="{{ $row->splitGuid }}" @class(['alt' => $loop->even])>
            @if ($editing === $row->splitGuid)
                @include($splitMode ? 'livewire.partials.split-editor' : 'livewire.partials.edit-row')
            @else
            <tr @class(['split-row' => $row->isSplit])>
                <td class="nowrap">{{ $row->date }}</td>
                <td title="{{ $row->num }}">{{ $row->num }}</td>
                <td>
                    {{ $row->description }}
                    @if ($row->memo !== '')<div class="memo">{{ $row->memo }}</div>@endif
                </td>
                <td>
                    @if ($row->isSplit)
                        <button type="button" class="link" @click="open = !open" :aria-expanded="open">
                            <span x-text="open ? '▾' : '▸'"></span> Split ({{ $row->txSplitCount }})
                        </button>
                    @elseif ($row->category !== '')
                        {{ $row->category }}
                    @else
                        <span class="muted">—</span>
                    @endif
                </td>
                <td class="c" title="{{ $stateTitle[$row->reconcile] ?? '' }}">
                    @if ($writable && $row->reconcile !== 'y')
                        <button type="button" class="cleared-btn" wire:click="toggleCleared('{{ $row->splitGuid }}', '{{ $row->reconcile }}')"
                                title="{{ $row->reconcile === 'c' ? 'Cleared: click to clear' : 'Not cleared: click to mark cleared' }}">{{ $row->reconcile === 'c' ? 'c' : '·' }}</button>
                    @else
                        {{ $stateLabel[$row->reconcile] ?? $row->reconcile }}
                    @endif
                </td>
                <td class="num">{{ $row->debit() ? Money::format($row->debit(), $scale) : '' }}</td>
                <td class="num">{{ $row->credit() ? Money::format($row->credit(), $scale) : '' }}</td>
                @php($run = $account->natural($row->running))
                <td @class(['num', 'neg' => $run->isNegative()])>{{ Money::format($run, $scale) }}</td>
                <td class="c rcpt">
                    @if ($row->attachment)
                        @if ($receipts->exists($row->attachment))
                            <a href="{{ route('receipts.show', ['f' => $row->attachment]) }}" target="_blank" rel="noopener" title="{{ rawurldecode($row->attachment) }}">📎</a>
                        @else
                            <span class="missing" title="Missing file: {{ rawurldecode($row->attachment) }}">⚠</span>
                        @endif
                    @endif
                    @if ($writable)
                        <form class="rcpt-form" method="post" action="{{ route('receipts.store', $row->txGuid) }}" enctype="multipart/form-data">
                            @csrf
                            <button type="button" class="icon" onclick="this.nextElementSibling.click()"
                                    title="{{ $row->attachment ? 'Replace the receipt' : 'Attach a receipt' }}"
                                    aria-label="{{ $row->attachment ? 'Replace the receipt' : 'Attach a receipt' }}">{{ $row->attachment ? '↻' : '＋' }}</button>
                            <input type="file" name="receipt" hidden accept="application/pdf,image/jpeg,image/png,image/gif,image/webp" onchange="this.form.submit()">
                        </form>
                        @if ($row->attachment)
                            <form class="rcpt-form" method="post" action="{{ route('receipts.destroy', $row->txGuid) }}"
                                  onsubmit="return confirm('Remove the receipt link from this transaction? The file itself stays in the receipts folder.')">
                                @csrf @method('DELETE')
                                <button class="icon danger" title="Remove the receipt link" aria-label="Remove the receipt link">✕</button>
                            </form>
                        @endif
                    @endif
                </td>
                @if ($writable)
                    <td class="actions nowrap">
                        @if ($row->category !== '' && $row->reconcile !== 'y')
                            <button type="button" class="icon" title="Edit" aria-label="Edit" wire:click="startEdit('{{ $row->splitGuid }}')">✎</button>
                        @endif
                        @if ($row->reconcile !== 'y')
                            <button type="button" class="icon danger" title="Delete" aria-label="Delete"
                                    wire:click="delete('{{ $row->txGuid }}', '{{ $tokens[$row->txGuid] ?? '' }}')"
                                    wire:confirm="Delete '{{ $row->description }}'? A backup is taken first, but this cannot be undone from here.">🗑</button>
                        @endif
                    </td>
                @endif
            </tr>
            @endif
            @if ($row->isSplit && $editing !== $row->splitGuid)
                @foreach ($row->others as $o)
                    <tr class="sub" x-show="open" x-cloak>
                        <td colspan="3" class="sub-memo">{{ $o['memo'] }}</td>
                        <td>{{ $o['account'] }}</td>
                        <td></td>
                        <td class="num">{{ $o['amount']->isNegative() ? Money::format($o['amount']->negate(), $scale) : '' }}</td>
                        <td class="num">{{ ! $o['amount']->isNegative() ? Money::format($o['amount'], $scale) : '' }}</td>
                        <td colspan="{{ $writable ? 3 : 2 }}"></td>
                    </tr>
                @endforeach
            @endif
            </tbody>
        @empty
            <tbody><tr><td colspan="{{ $writable ? 10 : 9 }}" class="empty">
                @if ($allCount === 0) No transactions in this account. @else No transactions match these filters. @endif
            </td></tr></tbody>
        @endforelse
    </table>
    </div>

    @if ($editing !== null)
        <datalist id="payee-list">@foreach ($payees as $p)<option value="{{ $p }}"></option>@endforeach</datalist>
        <datalist id="category-list">@foreach ($categories as $c)<option value="{{ $c }}"></option>@endforeach</datalist>
    @endif

    <footer class="pager">
        <span class="muted small">
            @if ($total > 0)
                Showing {{ number_format(($currentPage - 1) * $perPage + 1) }}–{{ number_format(min($currentPage * $perPage, $total)) }} of {{ number_format($total) }}
                @if ($filtered) (filtered from {{ number_format($allCount) }}) @endif
            @endif
        </span>
        @if ($lastPage > 1)
            <span>
                <button type="button" wire:click="goToPage({{ $currentPage - 1 }})" @disabled($currentPage <= 1)>← Prev</button>
                <span class="small">Page {{ $currentPage }} / {{ $lastPage }}</span>
                <button type="button" wire:click="goToPage({{ $currentPage + 1 }})" @disabled($currentPage >= $lastPage)>Next →</button>
            </span>
        @endif
    </footer>
</div>
