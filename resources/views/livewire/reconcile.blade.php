@php
    $writable = $unavailable === null;
    $reg = route('accounts.show', $account->guid);
@endphp
<div class="accounts-page recon-page"
     x-data="reconciler(@js($config + ['date' => '', 'ending' => '']))"
     x-init="if (!date) date = new Date().toLocaleDateString('en-CA')">
    <header class="reg-head">
        <div>
            <h1>Reconcile {{ $account->fullname }}</h1>
            <div class="muted small">Tick what appears on the statement. When the difference is zero, finish.</div>
        </div>
        <div class="reg-actions"><a class="btn-link" href="{{ $reg }}">← Back to the register</a></div>
    </header>

    @if (session('reconcile_notice'))<div class="banner ok" role="status">{{ session('reconcile_notice') }}</div>@endif
    @if ($failure)<div class="banner err" role="alert">{{ $failure }}</div>@endif
    @if (! $writable)<div class="banner warn">Read-only: {{ $unavailable }} You can look, but not save.</div>@endif

    <section class="recon-top">
        <div class="recon-inputs">
            <label><span class="lbl">Statement date</span>
                <input type="date" x-model="date" aria-label="Statement date"></label>
            <label><span class="lbl">Ending balance</span>
                <input type="text" inputmode="decimal" x-model="ending" placeholder="0.00" aria-label="Ending balance" autocomplete="off"></label>
        </div>
        <dl class="recon-sums" aria-live="polite">
            <div><dt>Starting balance</dt><dd x-text="money(start)"></dd></div>
            <div><dt>Ending balance</dt><dd x-text="endingMinor === null ? '—' : money(endingMinor)"></dd></div>
            <div><dt>Reconciled balance</dt><dd x-text="money(reconciledMinor)"></dd></div>
            <div :class="differenceMinor === 0 ? 'recon-zero' : 'recon-off'"><dt>Difference</dt>
                <dd x-text="differenceMinor === null ? '—' : money(differenceMinor)" data-difference></dd></div>
        </dl>
    </section>

    @if ($data['reconciledCount'] === 0 && count($data['rows']))
        <p class="muted small">Nothing in this account has been reconciled yet, so the starting balance is zero and every
            transaction up to the statement date is listed. Cleared (c) ones start ticked.</p>
    @endif

    <div class="recon-panes">
        @foreach ([['debits', $labels[0], 'Funds in'], ['credits', $labels[1], 'Funds out']] as [$list, $label, $hint])
            <section class="recon-pane" aria-label="{{ $label }}s">
                <h2>{{ $label }}s <span class="muted small" x-text="'(' + countOf({{ $list }}) + ' of ' + {{ $list }}.length + ' ticked · ' + abs(sumOf({{ $list }})) + ')'"></span></h2>
                <div class="recon-pane-actions">
                    <button type="button" class="link" @click="tickAll({{ $list }}, true)">Tick all</button>
                    <button type="button" class="link" @click="tickAll({{ $list }}, false)">Untick all</button>
                </div>
                <table class="grid">
                    <thead><tr><th></th><th>Date</th><th>Num</th><th>Description</th><th class="num">{{ $label }}</th></tr></thead>
                    <tbody>
                    <template x-for="r in {{ $list }}" :key="r.g">
                        <tr :class="checked[r.g] ? 'recon-on' : ''">
                            <td><input type="checkbox" :checked="checked[r.g]" @change="checked[r.g] = $event.target.checked" :aria-label="'Tick ' + r.desc"></td>
                            <td class="nowrap" x-text="r.d"></td>
                            <td x-text="r.n"></td>
                            <td><span x-text="r.desc"></span><span class="muted small" x-show="r.memo" x-text="' — ' + r.memo"></span></td>
                            <td class="num nowrap" x-text="abs(r.a)"></td>
                        </tr>
                    </template>
                    <tr x-show="{{ $list }}.length === 0"><td colspan="5" class="muted">Nothing up to this date.</td></tr>
                    </tbody>
                </table>
            </section>
        @endforeach
    </div>

    <section class="acct-form recon-foot">
        <div class="form-actions">
            <button type="button" class="primary" :disabled="!canFinish || busy || {{ $writable ? 'false' : 'true' }}"
                    @click="busy = true; $wire.apply(@js($data['token']), date, ending, tickedList, true).finally(() => busy = false)">Finish reconciliation</button>
            <button type="button" :disabled="busy || {{ $writable ? 'false' : 'true' }}"
                    @click="busy = true; $wire.apply(@js($data['token']), date, ending, tickedList, false).finally(() => busy = false)"
                    title="Keep the ticks as cleared (c) and come back later">Save progress</button>
            <span class="muted small" x-show="!canFinish" x-text="differenceMinor === null ? 'Enter the ending balance from the statement.' : (tickedList.length === 0 ? 'Tick the transactions on the statement.' : 'Finish unlocks when the difference is zero.')"></span>
        </div>
        <p class="muted small">Finishing marks the ticked transactions reconciled (y) with the statement date. Anything not ticked stays as it was.
            The book is backed up first. Reconciled transactions can only be changed in GnuCash.</p>
    </section>
</div>

@push('head')
    <script src="{{ asset('js/reconcile.js') }}"></script>
@endpush
