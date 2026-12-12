@extends('layouts.app', ['title' => 'Income statement'])
@php use App\Gnucash\Support\Money; @endphp

@section('content')
<h1>Reports</h1>
@include('reports._nav')
<form method="get" class="filters report-form">
    <label>From <input type="date" name="from" value="{{ $from }}" required></label>
    <label>To <input type="date" name="to" value="{{ $to }}" required></label>
    <label><input type="checkbox" name="zero" value="1" @checked($showZero)> Show zero accounts</label>
    <button class="primary">Run</button>
    <a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}">Download CSV</a>
</form>
<div class="presets small muted">Quick: @foreach ($presets as $p)<a href="{{ route('reports.income-statement', ['from' => $p['from'], 'to' => $p['to']]) }}">{{ $p['label'] }}</a>@if(! $loop->last) · @endif @endforeach</div>

@include('reports._expander')
@push('scripts')<script src="{{ asset('js/statement.js') }}" defer></script>@endpush

<h2>Income statement, {{ $from }} to {{ $to }}</h2>
@include('reports._section', ['section' => $report->income])
<div style="height:14px"></div>
@include('reports._section', ['section' => $report->expense])
<table class="grid statement net"><tbody>
    <tr><th>Net income (income − expenses)</th><th @class(['num', 'neg' => $report->net->isNegative()])>{{ Money::format($report->net) }}</th></tr>
</tbody></table>
@endsection
