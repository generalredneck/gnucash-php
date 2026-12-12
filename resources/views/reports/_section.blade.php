@php
    use App\Gnucash\Support\Money;

    // Work out each line's parent (for the accordion) from the depth-ordered list.
    $stack = [];
    $rows = [];
    foreach ($section->lines as $i => $l) {
        $stack = array_slice($stack, 0, $l->depth);
        $parent = $l->depth > 0 ? ($stack[$l->depth - 1] ?? null) : null;
        $stack[$l->depth] = $l->guid;
        $next = $section->lines[$i + 1] ?? null;
        $rows[] = ['l' => $l, 'parent' => $parent, 'hasChildren' => $next !== null && $next->depth > $l->depth];
    }
@endphp
<table class="grid statement" data-collapsible>
    <thead><tr><th>{{ $section->title }}</th><th class="num">Amount</th></tr></thead>
    <tbody>
    @forelse ($rows as $r)
        @php($l = $r['l'])
        <tr id="r-{{ $l->guid }}" @if ($r['parent']) data-parent="r-{{ $r['parent'] }}" @endif @class(['parent' => $r['hasChildren'], 'leaf' => ! $r['hasChildren']])>
            <td class="acct" style="--depth: {{ $l->depth }}"><div class="acct-in">
                @if ($r['hasChildren'])
                    <button type="button" class="stmt-toggle" aria-expanded="true" aria-label="Show or hide the accounts under {{ $l->name }}"></button>
                @else
                    <span class="stmt-gap"></span>
                @endif
                <a href="{{ route('accounts.show', $l->guid) }}">{{ $l->name }}</a>
            </div></td>
            <td @class(['num', 'neg' => $l->total->isNegative()])>{{ Money::format($l->total, $l->scale) }}</td>
        </tr>
        @if ($r['hasChildren'] && ! $l->own->isZero())
            {{-- The parent has transactions of its own: show them, so the rows under it add up to its subtotal. --}}
            <tr id="r-{{ $l->guid }}-own" data-parent="r-{{ $l->guid }}" class="leaf own">
                <td class="acct" style="--depth: {{ $l->depth + 1 }}"><div class="acct-in"><span class="stmt-gap"></span><a href="{{ route('accounts.show', $l->guid) }}">{{ $l->name }} itself</a></div></td>
                <td @class(['num', 'neg' => $l->own->isNegative()])>{{ Money::format($l->own, $l->scale) }}</td>
            </tr>
        @endif
    @empty
        <tr><td colspan="2" class="empty">Nothing in this period.</td></tr>
    @endforelse
    </tbody>
    <tfoot><tr><th>Total {{ $section->title }}</th><th @class(['num', 'neg' => $section->total->isNegative()])>{{ Money::format($section->total) }}</th></tr></tfoot>
</table>
