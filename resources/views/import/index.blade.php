@extends('layouts.app')
@section('content')
<div class="accounts-page">
    <header class="reg-head">
        <div>
            <h1>Import transactions</h1>
            <div class="muted small">Bring in a bank or payment-processor CSV. You review every line before anything is written.</div>
        </div>
    </header>

    @if (session('import_notice'))<div class="banner ok" role="status">{{ session('import_notice') }}</div>@endif
    @if (session('import_error'))<div class="banner err" role="alert">{{ session('import_error') }}</div>@endif

    <form class="acct-form" method="post" action="{{ route('import.upload') }}" enctype="multipart/form-data">
        @csrf
        <h2>Select a file</h2>
        <p class="muted small">Next you choose the account, the saved settings and how the columns are laid out, as in GnuCash.</p>
        <div class="acct-grid">
            <label><span class="lbl">CSV file</span>
                <input type="file" name="csv" accept=".csv,.txt,.tsv,text/csv,text/plain" required aria-label="CSV file">
            </label>
        </div>
        <div class="form-actions"><button type="submit" class="primary">Continue →</button></div>
    </form>

    <form class="acct-form" method="post" action="{{ route('import.presets') }}" enctype="multipart/form-data" style="margin-top:18px">
        @csrf
        <h2>Saved settings</h2>
        <p class="muted small">
            Each saved setting remembers a file layout: the separator, the lines to skip, the date format and which column is which.
            To bring in the ones you made in GnuCash, upload its state file for the book: <code>&lt;book name&gt;.gcm</code>, in
            <code>~/.local/share/gnucash/books/</code> (Flatpak: <code>~/.var/app/org.gnucash.GnuCash/data/gnucash/books/</code>).
            Only the CSV-import settings are read from it; nothing else in the file is kept.
        </p>
        <div class="acct-grid">
            <label><span class="lbl">GnuCash settings file (.gcm)</span>
                <input type="file" name="gcm" accept=".gcm,text/plain" required aria-label="GnuCash settings file">
            </label>
        </div>
        <div class="form-actions"><button type="submit" class="primary">Import settings</button></div>

        @if (count($presets))
            <table class="grid" style="margin-top:12px">
                <thead><tr><th>Name</th><th>For account</th><th>Layout</th><th></th></tr></thead>
                <tbody>
                @foreach ($presets as $name => $p)
                    <tr>
                        <td>{{ $name }}</td>
                        <td class="muted small">{{ $p->accountName ?? '—' }}</td>
                        <td class="muted small">
                            {{ $p->delimiter === "\t" ? 'tab' : ($p->delimiter ?? 'auto') }}-separated · skip {{ $p->skipTop }} ·
                            {{ $p->dateFormat === 'auto' ? 'date auto' : \App\Gnucash\Import\DateParser::FORMATS[$p->dateFormat][0] }}
                        </td>
                        <td>
                            <button type="submit" class="link" formaction="{{ route('import.presets.delete') }}" name="name" value="{{ $name }}"
                                    formnovalidate onclick="return confirm('Delete these saved settings?')">Delete</button>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </form>
</div>
@endsection
