@extends('layouts.app', ['title' => 'Health'])

@section('content')
<h1>Book health</h1>
@if ($summary['errors'] === 0 && $summary['warnings'] === 0)
    <div class="banner ok">✓ No errors or warnings. @if ($summary['info'] > 0)<span class="muted">{{ $summary['info'] }} informational {{ \Illuminate\Support\Str::plural('note', $summary['info']) }} below.</span>@endif</div>
@else
    <div class="banner {{ $summary['errors'] ? 'err' : 'warn' }}">
        {{ $summary['errors'] }} {{ \Illuminate\Support\Str::plural('error', $summary['errors']) }},
        {{ $summary['warnings'] }} {{ \Illuminate\Support\Str::plural('warning', $summary['warnings']) }}@if ($summary['info']), {{ $summary['info'] }} info @endif
    </div>
@endif

@foreach ($results as $r)
    <details class="check {{ $r->severity }}" @if ($r->hasFindings() && $r->severity !== 'info') open @endif>
        <summary>
            <span class="badge {{ $r->hasFindings() ? $r->severity : 'clear' }}">{{ $r->hasFindings() ? $r->total : '✓' }}</span>
            <strong>{{ $r->title }}</strong>
            <span class="muted small">{{ strtoupper($r->severity) }}</span>
        </summary>
        <p class="muted small why">{{ $r->why }}</p>
        @if ($r->hasFindings())
            <table class="grid">
                <thead><tr><th>Date</th><th>Payee</th><th>Problem</th><th></th></tr></thead>
                <tbody>
                @foreach ($r->findings as $f)
                    <tr>
                        <td class="nowrap">{{ $f->date }}</td>
                        <td>{{ $f->title }}</td>
                        <td>{{ $f->detail }}</td>
                        <td class="nowrap">
                            @if ($f->accountGuid)
                                <a href="{{ route('accounts.show', array_merge(['guid' => $f->accountGuid], $f->query ? ['q' => $f->query['q'] ?? null, 'from' => $f->query['from'] ?? null, 'to' => $f->query['to'] ?? null] : [])) }}">Open in register →</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if ($r->total > count($r->findings))
                <p class="muted small">Showing the first {{ count($r->findings) }} of {{ number_format($r->total) }}.</p>
            @endif
        @else
            <p class="ok-note">Nothing found.</p>
        @endif
    </details>
@endforeach
@endsection
