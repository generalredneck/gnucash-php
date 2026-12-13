@php
    $nodes = app(\App\Gnucash\Services\AccountTree::class)->load();
    $holders = app(\App\Gnucash\Services\LockInspector::class)->holders();
    $currentGuid = request()->route('guid');
    $open = [];
    for ($g = $currentGuid; $g !== null && isset($nodes[$g]); $g = $nodes[$g]->parentGuid) { $open[$g] = true; }
    $top = array_values(array_filter($nodes, fn ($n) => $n->depth === 0));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Ledger' }} · gnucash-php</title>
    <link rel="stylesheet" href="{{ asset('css/ledger.css') }}">
    <script src="{{ asset('js/open-state.js') }}?v={{ filemtime(public_path('js/open-state.js')) }}"></script>
    @stack('head')
    @livewireStyles
</head>
<body>
<div class="shell" x-data="{ q: '', showHidden: false }">
    <aside class="sidebar">
        <a class="brand" href="{{ route('overview') }}">gnucash-php</a>
 <nav class="topnav" aria-label="Sections">
            <a href="{{ route('overview') }}" @class(['on' => request()->routeIs('overview')])>Overview</a>
            <a href="{{ route('accounts.manage') }}" @class(['on' => request()->routeIs('accounts.manage')])>Accounts</a>
            <a href="{{ route('import') }}" @class(['on' => request()->routeIs('import*')])>Import</a>
            <a href="{{ route('health') }}" @class(['on' => request()->routeIs('health')])>Health</a>
            <a href="{{ route('reports.income-statement') }}" @class(['on' => request()->routeIs('reports.*')])>Reports</a>
        </nav>
        @if (config('gnucash.auth.enabled'))
            <form method="post" action="{{ route('logout') }}" class="logout-form">@csrf<button type="submit" class="linklike small muted">Log out</button></form>
        @endif
        <input class="acct-search" type="search" placeholder="Find account…" x-model="q" aria-label="Find account">
        <label class="small muted"><input type="checkbox" x-model="showHidden"> Show hidden accounts</label>
        {{-- Shown by sidebar.js: without it these buttons would do nothing. --}}
        <div class="tree-tools small" x-show="q.trim() === ''" hidden>
            <button type="button" class="linkish" data-tree-all="expand">Expand all</button> ·
            <button type="button" class="linkish" data-tree-all="collapse">Collapse all</button>
        </div>

        <nav x-show="q.trim() === ''" aria-label="Accounts">
            <ul class="tree" data-tree>
                @foreach ($top as $node)
                    @include('partials.account-node', ['node' => $node, 'open' => $open, 'currentGuid' => $currentGuid])
                @endforeach
            </ul>
            <script src="{{ asset('js/sidebar.js') }}?v={{ filemtime(public_path('js/sidebar.js')) }}"></script>
        </nav>

        <ul class="flat" x-show="q.trim() !== ''" x-cloak>
            @foreach ($nodes as $node)
                <li data-name="{{ mb_strtolower($node->fullname) }}"
                    x-show="$el.dataset.name.includes(q.trim().toLowerCase()) && (showHidden || {{ $node->hidden ? 'false' : 'true' }})">
                    <a href="{{ route('accounts.show', $node->guid) }}" @class(['current' => $node->guid === $currentGuid])>
                        {{ $node->fullname }}
                    </a>
                </li>
            @endforeach
        </ul>
    </aside>

    <main class="main">
        @if ($holders !== [])
            <div class="banner warn" role="status">
                GnuCash has this book locked
                ({{ implode(', ', array_map(fn ($h) => ($h['hostname'] ?? '?').' pid '.($h['pid'] ?? '?'), $holders)) }}).
                Reading is safe; editing (Phase 2) will stay disabled while the lock is held.
            </div>
        @endif
        {{ $slot ?? '' }}
        @yield('content')
    </main>
</div>
@livewireScripts
@stack('scripts')
</body>
</html>
