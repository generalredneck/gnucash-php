@extends('layouts.app', ['title' => 'Trial balance'])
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
<div class="presets small muted">Quick: @foreach ($presets as $p)<a href="{{ route('reports.trial-balance', ['as_of' => $p['as_of']]) }}">{{ $p['label'] }}</a>@if(! $loop->last) · @endif @endforeach</div>

<h2>Trial balance as of {{ $asOf }}</h2>
<table class="grid statement">
    <thead><tr><th>Account</th><th>Type</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
    <tbody>
    @forelse ($report->rows as $r)
        <tr>
            <td><a href="{{ route('accounts.show', $r['line']->guid) }}">{{ $r['line']->fullname }}</a></td>
            <td class="muted small">{{ $r['line']->type->value }}</td>
            <td class="num">{{ $r['debit'] ? Money::format($r['debit'], $r['line']->scale) : '' }}</td>
            <td class="num">{{ $r['credit'] ? Money::format($r['credit'], $r['line']->scale) : '' }}</td>
        </tr>
    @empty
        <tr><td colspan="4" class="empty">No transactions on or before this date.</td></tr>
    @endforelse
    </tbody>
    <tfoot><tr><th colspan="2">Total</th><th class="num">{{ Money::format($report->debits) }}</th><th class="num">{{ Money::format($report->credits) }}</th></tr></tfoot>
</table>
@if ($report->balanced())
    <p class="ok-note">✓ Debits equal credits.</p>
@else
    <div class="banner err" role="alert">Debits and credits differ by {{ Money::format($report->debits->sub($report->credits)) }}. Run the <a href="{{ route('health') }}">health checks</a>.</div>
@endif
@endsection
