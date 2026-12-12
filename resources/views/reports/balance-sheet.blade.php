@extends('layouts.app', ['title' => 'Balance sheet'])
@php use App\Gnucash\Support\Money; @endphp

@section('content')
<h1>Reports</h1>
@include('reports._nav')
<form method="get" class="filters report-form">
    <label>As of <input type="date" name="as_of" value="{{ $asOf }}" required></label>
    <label><input type="checkbox" name="zero" value="1" @checked($showZero)> Show zero accounts</label>
    <button class="primary">Run</button>
    <a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}">Download CSV</a>
</form>
<div class="presets small muted">Quick: @foreach ($presets as $p)<a href="{{ route('reports.balance-sheet', ['as_of' => $p['as_of']]) }}">{{ $p['label'] }}</a>@if(! $loop->last) · @endif @endforeach</div>

@include('reports._expander')
@push('scripts')<script src="{{ asset('js/statement.js') }}" defer></script>@endpush

<h2>Balance sheet as of {{ $asOf }}</h2>
@include('reports._section', ['section' => $report->assets])
<div style="height:14px"></div>
@include('reports._section', ['section' => $report->liabilities])
<div style="height:14px"></div>
@include('reports._section', ['section' => $report->equity])
@if ($report->other)<div style="height:14px"></div>@include('reports._section', ['section' => $report->other])@endif
<table class="grid statement net"><tbody>
    <tr><td>Net income not yet closed to equity</td><td @class(['num', 'neg' => $report->netIncome->isNegative()])>{{ Money::format($report->netIncome) }}</td></tr>
    <tr><th>Total liabilities and equity</th><th class="num">{{ Money::format($report->totalLiabilitiesAndEquity) }}</th></tr>
    <tr><th>Total assets</th><th class="num">{{ Money::format($report->totalAssets) }}</th></tr>
</tbody></table>
@if ($report->difference->isZero())
    <p class="ok-note">✓ Assets equal liabilities plus equity plus net income.</p>
@else
    <div class="banner err" role="alert">Out of balance by {{ Money::format($report->difference) }}. Run the <a href="{{ route('health') }}">health checks</a>.</div>
@endif
@endsection
