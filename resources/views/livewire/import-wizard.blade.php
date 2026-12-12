@php
    use App\Gnucash\Import\DateParser;
    use App\Gnucash\Support\Amount;
    use App\Gnucash\Support\Money;
    $writable = $unavailable === null;
    $scale = $plan['scale'] ?? ($account->scale ?? 2);
    $statusLabel = ['new' => 'New', 'imported' => 'Imported before', 'match' => 'Already in book', 'maybe' => 'Possible duplicate', 'skipped' => 'Nothing to import', 'error' => 'Problem'];
@endphp
<div class="accounts-page import-page">
    <header class="reg-head">
        <div>
            <h1>Import transactions{{ $account ? ' into '.$account->fullname : '' }}</h1>
            <div class="muted small">{{ $fileName }}@if ($step === 'review' && $plan) · {{ $plan['delimiter'] === "\t" ? 'tab' : $plan['delimiter'] }}-separated · {{ $plan['encoding'] }}@endif</div>
        </div>
        <div class="reg-actions"><a class="btn-link" href="{{ route('import') }}">Start over</a></div>
    </header>

    @if ($notice)<div class="banner ok" role="status">{{ $notice }}</div>@endif
    @if ($failure)<div class="banner err" role="alert">{{ $failure }}</div>@endif
    @if ($problem)<div class="banner err" role="alert">{{ $problem }}</div>@endif
    @if (! $writable)<div class="banner warn">Read-only: {{ $unavailable }} You can review the file but not import it.</div>@endif

    @if ($step === 'map')
        <section class="acct-form">
            <h2>How is this file laid out?</h2>
            <p class="muted small">Tell the importer which column is which. Columns can be left as "Ignore". Several amount columns are added together;
                "Amount (negated)" and "Withdrawal" are subtracted.</p>

            <div class="acct-grid imp-top">
                <label><span class="lbl">Settings</span>
                    <select aria-label="Saved settings" wire:change="applyPreset($event.target.value)">
                        <option value="">No Settings</option>
                        @foreach ($presets as $p)<option value="{{ $p }}" @selected($p === $presetName)>{{ $p }}</option>@endforeach
                    </select>
                </label>
                <label><span class="lbl">Account</span>
                    <select wire:model.live="accountGuid" aria-label="Account to import into">
                        <option value="">Choose the account…</option>
                        @foreach ($accounts as $n)<option value="{{ $n->guid }}" @selected($n->guid === $accountGuid)>{{ $n->fullname }}</option>@endforeach
                    </select>
                </label>
                <div class="imp-save">
                    <input type="text" wire:model="presetName" placeholder="Name to save these settings" aria-label="Name for these settings" maxlength="80">
                    <button type="button" wire:click="savePreset">Save settings</button>
                </div>
            </div>
            @if ($hint)
                <p class="muted small">You last used the settings “{{ $hint }}” for this account.
                    <button type="button" class="link" wire:click="applyPreset(@js($hint))">Use them</button></p>
            @endif

            <div class="acct-grid imp-opts">
                <label><span class="lbl">Separator</span>
                    <select wire:model.live="delim" aria-label="Separator">
                        <option value="auto">Detect</option><option value="comma">Comma</option><option value="semicolon">Semicolon</option>
                        <option value="tab">Tab</option><option value="pipe">Pipe |</option>
                    </select></label>
                <label><span class="lbl">Lines to skip at the top</span>
                    <input type="number" min="0" max="1000" wire:model.live.debounce.400ms="map.skipTop" aria-label="Lines to skip at the top"></label>
                <label><span class="lbl">Lines to skip at the bottom</span>
                    <input type="number" min="0" max="1000" wire:model="map.skipBottom" aria-label="Lines to skip at the bottom"></label>
                <label><span class="lbl">Date format</span>
                    <select wire:model="map.dateFormat" aria-label="Date format">
                        <option value="auto">Detect</option>
                        @foreach (DateParser::FORMATS as $k => [$label]) <option value="{{ $k }}">{{ $label }}</option> @endforeach
                    </select></label>
                <label><span class="lbl">Decimal mark</span>
                    <select wire:model="map.decimal" aria-label="Decimal mark"><option value=".">Period (1,234.56)</option><option value=",">Comma (1.234,56)</option></select></label>
            </div>

            @if ($records)
                <div class="imp-scroll">
                <table class="grid imp-preview">
                    <thead><tr><th>Line</th>
                        @for ($c = 0; $c < $width; $c++)
                            <th><select wire:model="map.roles.{{ $c }}" aria-label="Column {{ $c + 1 }} is">
                                @foreach ($roles as $k => $label) <option value="{{ $k }}" @selected(($mapping->roles[$c] ?? 'none') === $k)>{{ $label }}</option> @endforeach
                            </select></th>
                        @endfor
                    </tr></thead>
                    <tbody>
                    @foreach ($records as $n => $r)
                        <tr @class(['muted' => $n < ($mapping->skipTop)])>
                            <td class="muted small">{{ $r['line'] }}</td>
                            @for ($c = 0; $c < $width; $c++)<td>{{ $r['cells'][$c] ?? '' }}</td>@endfor
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
                <p class="muted small">Showing the first {{ count($records) }} lines. Greyed lines are skipped.</p>
            @endif

            <div class="form-actions">
                <button type="button" class="primary" wire:click="preview" wire:loading.attr="disabled">Review the lines →</button>
            </div>
        </section>
    @elseif ($plan)
        <section class="imp-summary">
            <div>
                <strong>{{ $toAdd }}</strong> to add · <strong>{{ $toClear }}</strong> to mark cleared ·
                <span class="muted">{{ $counts['imported'] }} imported before · {{ $counts['match'] + $counts['maybe'] }} look like existing transactions · {{ $counts['skipped'] }} nothing to import · {{ $counts['error'] }} unreadable</span>
            </div>
            @foreach ($plan['notes'] as $note)<div class="banner warn">{{ $note }}</div>@endforeach
            <div class="imp-filters" role="group" aria-label="Show">
                @foreach (['all' => 'All', 'new' => 'New', 'review' => 'Look like existing', 'imported' => 'Imported before', 'problems' => 'Problems & skipped'] as $k => $label)
                    <button type="button" @class(['link', 'on' => $show === $k]) wire:click="setShow('{{ $k }}')">{{ $label }}</button>
                @endforeach
                <button type="button" class="link" wire:click="editMapping">⚙ Change how the file is read</button>
            </div>
            <div class="imp-bulk">
                <input type="text" list="imp-cats" wire:model="bulkCategory" placeholder="Category for every new line without one" aria-label="Category for every new line without one">
                <button type="button" wire:click="fillEmpty">Fill empty categories</button>
            </div>
        </section>

        <datalist id="imp-cats">@foreach ($categories as $c)<option value="{{ $c }}"></option>@endforeach</datalist>

        <table class="grid imp-table">
            <thead><tr><th>Action</th><th>Date</th><th>Description</th><th class="num">Amount</th><th>Category</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php
                    $i = $r['i'];
                    $canAdd = in_array($r['status'], ['new', 'match', 'maybe'], true);
                    $canClear = in_array($r['status'], ['match', 'maybe'], true) && ($r['match']['split'] ?? null);
                @endphp
                <tr wire:key="imp-{{ $i }}" @class(['imp-skip' => $r['action'] === 'skip', 'imp-err' => $r['status'] === 'error' || isset($rowErrors[$i])])>
                    <td>
                        @if ($canAdd || $canClear)
                            <select wire:model="edits.{{ $i }}.action" aria-label="Action for line {{ $r['line'] }}">
                                <option value="">{{ ['add' => 'Add', 'clear' => 'Mark cleared', 'skip' => 'Skip'][$r['action']] }} (suggested)</option>
                                @if ($canAdd)<option value="add">Add</option>@endif
                                @if ($canClear)<option value="clear">Mark cleared</option>@endif
                                <option value="skip">Skip</option>
                            </select>
                        @else
                            <span class="muted">Skip</span>
                        @endif
                    </td>
                    <td class="nowrap">{{ $r['date'] ?: $r['dateRaw'] }}</td>
                    <td>
                        {{ $r['payee'] }}
                        @if ($r['memo'])<div class="muted small">{{ $r['memo'] }}</div>@endif
                        <div class="muted small">line {{ $r['line'] }}</div>
                    </td>
                    <td class="num nowrap">@if ($r['amount'] !== null){{ Money::format(new Amount($r['amount'], 10 ** $scale), $scale) }}@endif</td>
                    <td>
                        @if ($r['status'] === 'new' || $r['action'] === 'add')
                            <input type="text" list="imp-cats" wire:model="edits.{{ $i }}.category" placeholder="Category…" aria-label="Category for line {{ $r['line'] }}" @class(['err' => isset($rowErrors[$i])])>
                            @if ($r['suggestion'] && ($edits[$i]['category'] ?? $r['category']) === $r['category'])
                                <div class="muted small">suggested ({{ (int) round($r['suggestion']['confidence'] * 100) }}%, from {{ $r['suggestion']['basis'] }})</div>
                            @endif
                        @endif
                    </td>
                    <td class="small">
                        {{ $statusLabel[$r['status']] }}
                        @if ($r['reason'] && $r['status'] !== 'new')<div class="muted">{{ $r['reason'] }}</div>@endif
                        @if ($r['match'])<div class="muted">{{ $r['match']['date'] }} “{{ $r['match']['description'] }}”</div>@endif
                        @foreach ($r['errors'] as $e)<div class="field-err">{{ $e }}</div>@endforeach
                        @foreach ($r['warnings'] as $w)<div class="muted">{{ $w }}</div>@endforeach
                        @if (isset($rowErrors[$i]))<div class="field-err">{{ $rowErrors[$i] }}</div>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No lines to show here.</td></tr>
            @endforelse
            </tbody>
        </table>

        @if ($lastPage > 1)
            <div class="pager" role="navigation" aria-label="Pages">
                <button type="button" class="link" wire:click="goto({{ $page - 1 }})" @disabled($page <= 1)>← Previous</button>
                <span>Page {{ $page }} of {{ $lastPage }} · {{ $shownCount }} lines</span>
                <button type="button" class="link" wire:click="goto({{ $page + 1 }})" @disabled($page >= $lastPage)>Next →</button>
            </div>
        @endif

        <section class="acct-form imp-foot">
            <div class="imp-save">
                <input type="text" wire:model="presetName" placeholder="Name these settings to reuse them" aria-label="Name for these settings" maxlength="80">
                <button type="button" wire:click="savePreset">Save settings</button>
            </div>
            <div class="form-actions">
                <button type="button" class="primary" wire:click="import" wire:loading.attr="disabled" @disabled(! $writable || ($toAdd + $toClear) === 0)>
                    {{ 'Import '.$toAdd.' new'.($toClear ? ' and mark '.$toClear.' cleared' : '') }}
                </button>
                <span class="muted small">Backs up the book first, then writes everything or nothing.</span>
            </div>
        </section>
    @endif
</div>
