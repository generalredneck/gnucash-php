@extends('layouts.app', ['title' => 'Overview'])

@section('content')
<h1>Overview</h1>

<div class="cards">
    <div class="card"><div class="muted small">Assets</div><div class="big">{{ \App\Gnucash\Support\Money::format($assets) }}</div></div>
    <div class="card"><div class="muted small">Liabilities</div><div class="big">{{ \App\Gnucash\Support\Money::format($liabilities->negate()) }}</div></div>
    <div class="card"><div class="muted small">Net worth</div><div class="big">{{ \App\Gnucash\Support\Money::format($netWorth) }}</div></div>
    <div class="card"><div class="muted small">Transactions</div><div class="big">{{ number_format($transactionCount) }}</div></div>
    <a class="card cardlink" href="{{ route('health') }}"><div class="muted small">Health</div>
        <div class="big {{ $health['errors'] ? 'neg' : '' }}">{{ $health['errors'] + $health['warnings'] === 0 ? '✓ All clear' : $health['errors'].' errors, '.$health['warnings'].' warnings' }}</div></a>
</div>

@if ($flags)
    <h2>Needs attention</h2>
    <ul class="flags">
        @foreach ($flags as $f)
            <li>
                <a href="{{ route('accounts.show', $f->guid) }}">{{ $f->fullname }}</a>
                holds <strong>{{ \App\Gnucash\Support\Money::format($f->balance, $f->scale) }}</strong>
                across {{ $f->splitCount }} {{ \Illuminate\Support\Str::plural('split', $f->splitCount) }}
                <span class="muted">— transactions GnuCash could not categorise.</span>
            </li>
        @endforeach
    </ul>
@endif

@if ($receiptsTotal > 0)
    <h2>Receipts</h2>
    <p>{{ $receiptsFound }} of {{ $receiptsTotal }} attached files were found in the receipts folder.
        @if ($receiptsFound < $receiptsTotal)<span class="muted">The rest show a “missing” marker in the register.</span>@endif
    </p>
@endif

<h2>Accounts</h2>
<table class="grid">
    <thead><tr><th>Account</th><th class="num">Balance</th></tr></thead>
    <tbody>
    @foreach ($groups as $g)
        @php($b = $g->natural($g->totalBalance))
        <tr><td><a href="{{ route('accounts.show', $g->guid) }}">{{ $g->name }}</a></td>
            <td @class(['num', 'neg' => $b->isNegative()])>{{ \App\Gnucash\Support\Money::format($b, $g->scale) }}</td></tr>
    @endforeach
    </tbody>
</table>
@endsection
