@php
    $isOpen = $node->depth === 0 || isset($open[$node->guid]);
    $bal = $node->natural($node->totalBalance);
@endphp
<li x-data="{ open: {{ $isOpen ? 'true' : 'false' }} }"
    @if ($node->hidden && $node->guid !== $currentGuid) x-show="showHidden" x-cloak @endif>
    <div @class(['row', 'current' => $node->guid === $currentGuid, 'placeholder' => $node->placeholder, 'hidden-acct' => $node->hidden])>
        @if ($node->children)
            <button type="button" class="twisty" @click="open = !open" :aria-expanded="open" aria-label="Expand {{ $node->name }}">
                <span x-text="open ? '▾' : '▸'"></span>
            </button>
        @else
            <span class="twisty"></span>
        @endif
        <a href="{{ route('accounts.show', $node->guid) }}" class="name">{{ $node->name }}</a>
        <span @class(['bal', 'neg' => $bal->isNegative()])>{{ \App\Gnucash\Support\Money::format($bal, $node->scale) }}</span>
    </div>
    @if ($node->children)
        <ul x-show="open" @if (! $isOpen) x-cloak @endif>
            @foreach ($node->children as $child)
                @include('partials.account-node', ['node' => $child])
            @endforeach
        </ul>
    @endif
</li>
