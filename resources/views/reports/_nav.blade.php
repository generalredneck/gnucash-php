<div class="report-tabs">
    <a href="{{ route('reports.income-statement') }}" @class(['on' => request()->routeIs('reports.income-statement')])>Income statement</a>
    <a href="{{ route('reports.balance-sheet') }}" @class(['on' => request()->routeIs('reports.balance-sheet')])>Balance sheet</a>
    <a href="{{ route('reports.trial-balance') }}" @class(['on' => request()->routeIs('reports.trial-balance')])>Trial balance</a>
</div>
@foreach ($notes ?? [] as $note)<div class="banner warn" role="status">{{ $note }}</div>@endforeach
@if ($mixed ?? false)<div class="banner warn" role="status">This book has accounts in more than one currency or commodity. Amounts are added as-is, <strong>not converted</strong>, so totals may not be meaningful.</div>@endif
