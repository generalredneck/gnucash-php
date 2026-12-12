{{-- Split editor: one transaction, any number of lines. Esc cancels; Enter in a text box saves.
     The tally under the lines is for guidance only: the server re-checks everything exactly. --}}
@php
    $own = $account->fullname;
    $scale = $account->scale;
    $lineCount = count($lines);
@endphp
<tr class="editrow split-editor"
    x-data="{
        scale: {{ (int) $scale }},
        units(v) {
            v = String(v ?? '').replace(/,/g, '').trim();
            if (v === '') return 0;
            const m = /^(\d*)(?:\.(\d*))?$/.exec(v);
            if (!m || (m[1] === '' && (m[2] ?? '') === '')) return null;
            const f = m[2] ?? '';
            if (f.length > this.scale) return null;
            return parseInt(m[1] || '0', 10) * 10 ** this.scale + parseInt((f + '0'.repeat(this.scale)).slice(0, this.scale) || '0', 10);
        },
        get t() {
            let d = 0, c = 0, bad = false;
            for (const l of ($wire.lines ?? [])) {
                const a = this.units(l.debit), b = this.units(l.credit);
                if (a === null || b === null) { bad = true; continue; }
                d += a; c += b;
            }
            return { d, c, diff: d - c, bad };
        },
        fmt(n) { return (Math.abs(n) / 10 ** this.scale).toLocaleString('en-US', { minimumFractionDigits: this.scale, maximumFractionDigits: this.scale }); },
    }"
    @keydown.escape.prevent="$wire.cancel()"
    @keydown.enter="if ($event.target.tagName === 'INPUT') { $event.preventDefault(); $wire.save(); }"
    x-init="$nextTick(() => $el.querySelector('[data-first]')?.focus())">
<td colspan="10">
<div class="se">
    <div class="se-head">
        <label>Date <input type="date" wire:model="split.date" data-first @class(['err' => isset($formErrors['date'])])></label>
        <label>Num <input type="text" wire:model="split.num" maxlength="100" @class(['err' => isset($formErrors['num'])])></label>
        <label class="grow">Payee <input type="text" wire:model="split.payee" list="payee-list" autocomplete="off" @class(['err' => isset($formErrors['payee'])])></label>
        <span class="se-title">Split transaction</span>
    </div>

    <table class="se-lines">
        <colgroup><col style="width:38%"><col style="width:24%"><col style="width:15%"><col style="width:15%"><col style="width:8%"></colgroup>
        <thead>
            <tr><th>Account</th><th>Memo</th><th class="num" title="Debits increase assets and expenses">Debit</th><th class="num" title="Credits increase income, liabilities and equity">Credit</th><th></th></tr>
        </thead>
        <tbody>
        @foreach ($lines as $i => $line)
            <tr wire:key="line-{{ $i }}" @class(['mine' => ($line['account'] ?? '') === $own])>
                <td><input type="text" wire:model="lines.{{ $i }}.account" list="category-list" autocomplete="off" placeholder="Account" aria-label="Account, line {{ $i + 1 }}" @class(['err' => isset($formErrors["lines.$i.account"]) || isset($formErrors["lines.$i.guid"])])></td>
                <td><input type="text" wire:model="lines.{{ $i }}.memo" placeholder="Memo" aria-label="Memo, line {{ $i + 1 }}" @class(['err' => isset($formErrors["lines.$i.memo"])])></td>
                <td><input type="text" inputmode="decimal" wire:model="lines.{{ $i }}.debit" placeholder="0.00" class="num" aria-label="Debit, line {{ $i + 1 }}" @class(['err' => isset($formErrors["lines.$i.debit"])])></td>
                <td><input type="text" inputmode="decimal" wire:model="lines.{{ $i }}.credit" placeholder="0.00" class="num" aria-label="Credit, line {{ $i + 1 }}" @class(['err' => isset($formErrors["lines.$i.credit"])])></td>
                <td class="nowrap">
                    <button type="button" class="icon" wire:click="balanceLine({{ $i }})" title="Put the amount that balances the transaction on this line" aria-label="Balance on line {{ $i + 1 }}">⚖</button>
                    <button type="button" class="icon danger" wire:click="removeLine({{ $i }})" title="{{ $lineCount > 2 ? 'Remove this line' : 'Clear this line' }}" aria-label="Remove line {{ $i + 1 }}">✕</button>
                </td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2"><button type="button" wire:click="addLine">＋ Add line</button></td>
                <td class="num"><span class="muted small">Total</span> <span x-text="fmt(t.d)"></span></td>
                <td class="num"><span class="muted small">Total</span> <span x-text="fmt(t.c)"></span></td>
                <td></td>
            </tr>
            <tr>
                <td colspan="5" class="se-status" aria-live="polite">
                    <span x-show="t.bad" x-cloak class="warn">Some amounts are not readable yet.</span>
                    <span x-show="!t.bad && t.diff === 0 && t.d > 0" x-cloak class="ok">✓ Balanced</span>
                    <span x-show="!t.bad && t.diff !== 0" x-cloak class="bad">Out of balance by <strong x-text="fmt(t.diff)"></strong>
                        (<span x-text="t.diff > 0 ? 'more debit than credit' : 'more credit than debit'"></span>). Use ⚖ to fill it in.</span>
                </td>
            </tr>
        </tfoot>
    </table>

    @if ($formErrors)
        <ul class="se-errors" role="alert">@foreach ($formErrors as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif

    <div class="se-actions">
        <button type="button" class="primary" wire:click="save" wire:loading.attr="disabled">Save</button>
        <button type="button" wire:click="cancel">Cancel</button>
        <span class="muted small">Debits must equal credits. The line in <strong>{{ $account->name }}</strong> is highlighted.</span>
    </div>
</div>
</td>
</tr>
