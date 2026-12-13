@php
    $reveal = isset($open[$node->guid]);                       // on the path to the account being viewed
    $isOpen = $node->depth === 0 || $reveal;                    // the view before any remembered choice is applied
    $bal = $node->natural($node->totalBalance);
@endphp
<li data-guid="{{ $node->guid }}"
    @if ($node->children) data-has-children data-open="{{ $isOpen ? '1' : '0' }}" @if ($reveal) data-reveal="1" @endif @endif
    @if ($node->hidden && $node->guid !== $currentGuid) x-show="showHidden" x-cloak @endif>
    <div @class(['row', 'current' => $node->guid === $currentGuid, 'placeholder' => $node->placeholder, 'hidden-acct' => $node->hidden])>
        @if ($node->children)
            <button type="button" class="twisty" data-tree-toggle aria-expanded="{{ $isOpen ? 'true' : 'false' }}" aria-label="Expand or collapse {{ $node->name }}"><span class="tw"></span></button>
        @else
            <span class="twisty"></span>
        @endif
        <a href="{{ route('accounts.show', $node->guid) }}" class="name">{{ $node->name }}</a>
        <span @class(['bal', 'neg' => $bal->isNegative()])>{{ \App\Gnucash\Support\Money::format($bal, $node->scale) }}</span>
    </div>
    @if ($node->children)
        <ul>
            @foreach ($node->children as $child)
                @include('partials.account-node', ['node' => $child])
            @endforeach
        </ul>
    @endif
</li>
