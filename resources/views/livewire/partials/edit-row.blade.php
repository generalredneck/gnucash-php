{{-- Inline editor row. Enter saves, Esc cancels. Values are deferred (sent with the next action). --}}
<tr class="editrow" x-data
    @keydown.enter.prevent="$wire.save()" @keydown.escape.prevent="$wire.cancel()"
    x-init="$nextTick(() => $el.querySelector('[data-first]')?.focus())">
    <td><input type="date" wire:model="form.date" data-first aria-label="Date" @class(['err' => isset($formErrors['date'])])></td>
    <td><input type="text" wire:model="form.num" maxlength="100" placeholder="Num" aria-label="Number" @class(['err' => isset($formErrors['num'])])></td>
    <td>
        <input type="text" wire:model="form.payee" wire:change="suggest" list="payee-list" autocomplete="off"
               placeholder="Payee" aria-label="Payee" @class(['err' => isset($formErrors['payee'])])>
        <input type="text" wire:model="form.memo" placeholder="Memo" aria-label="Memo" class="memo-in" @class(['err' => isset($formErrors['memo'])])>
    </td>
    <td><input type="text" wire:model="form.category" list="category-list" autocomplete="off"
               placeholder="Category" aria-label="Category" @class(['err' => isset($formErrors['category'])])></td>
    <td></td>
    <td><input type="text" inputmode="decimal" wire:model="form.debit" placeholder="0.00" aria-label="{{ $labels[0] }}" class="num" @class(['err' => isset($formErrors['debit'])])></td>
    <td><input type="text" inputmode="decimal" wire:model="form.credit" placeholder="0.00" aria-label="{{ $labels[1] }}" class="num" @class(['err' => isset($formErrors['credit'])])></td>
    <td></td>
    <td></td>
    <td class="actions nowrap">
        <button type="button" class="primary" wire:click="save" wire:loading.attr="disabled">Save</button>
        <button type="button" wire:click="cancel">Cancel</button>
        <button type="button" wire:click="toSplit" title="Spread this over more than two accounts">Split…</button>
    </td>
</tr>
@if ($formErrors)
    <tr class="editerr"><td colspan="10">
        <ul>@foreach ($formErrors as $field => $message)<li>{{ $message }}</li>@endforeach</ul>
    </td></tr>
@endif
