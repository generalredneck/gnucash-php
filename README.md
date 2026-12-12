# gnucash-php

A web ledger for GnuCash books stored in **SQLite** (File → Save As → sqlite3 in GnuCash).
Laravel 12, PHP 8.4, run entirely in Docker. XML books are not supported: convert a *copy*.

## Status: Phase 3 (health checks and reports) complete

Phase 3 adds the pages below (all read-only). Phase 2 (editing) adds:

| Feature | Notes |
|---|---|
| New / edit / delete | inline row editor; Enter saves, Esc cancels; payee and category autocomplete; known payees pre-fill category and amount |
| Cleared toggle | click the cleared mark (n ↔ c); reconciled (y) is left to GnuCash |
| Scope | ordinary two-split, same-currency transactions. Split, reconciled, multi-currency and stock transactions stay read-only ("edit in GnuCash") |
| Backups | consistent snapshot (`VACUUM INTO`) before a write session, at most one per 10 min, newest 40 kept, in `storage/gnucash/backups/` |
| Locking | the app holds a `gnclock` row only while writing, and refuses to write if anyone else holds it |
| Conflict detection | each edit/delete carries a fingerprint; a change made elsewhere is rejected, never overwritten |
| All-or-nothing | every write is one DB transaction; failures roll back and release the lock |
| Master switch | `GNUCASH_WRITABLE=false` makes the app strictly read-only |

```sh
docker compose run --rm app php artisan gnucash:info      # book, schema, lock, imbalance summary
docker compose run --rm app php artisan gnucash:backup    # snapshot now
docker compose run --rm app php artisan gnucash:unlock --host=<host> --pid=<pid>   # clear ONE stale lock (backs up first)
```

**Security:** the app has no login and can write to your book. `compose.yaml` publishes it on
`127.0.0.1` only. Do not expose it on a network without adding authentication.

**Do not** run desktop GnuCash on the same book while editing here; GnuCash caches the book and
would not see (or could overwrite) changes made by this app.

### Phase 3: reports and health (read-only)

| Page | What it does |
|---|---|
| `/reports/income-statement` | income and expenses between two dates (inclusive), with subtotals per parent account and net income |
| `/reports/balance-sheet` | assets, liabilities, equity as of a date. Net income not yet closed to equity is shown as its own line so the sheet balances: assets = liabilities + equity + net income |
| `/reports/trial-balance` | every account with a balance as a debit or credit; debit and credit totals must match |
| `/health` | ten data-quality checks, each linking to the transaction in the register (see below). A summary card is on the overview |

On the income statement and balance sheet, parent accounts are an accordion: each parent row shows its subtotal and a chevron that opens its sub-accounts (top heading open, everything beneath it collapsed; *Expand all* / *Collapse all* above the table). If a parent also has transactions of its own, an italic "X itself" row appears when it is open so the rows beneath always add up to the subtotal. Without JavaScript, and when printing, everything is shown.

All three reports have date presets (each year in the book, all time), a *Show zero accounts* toggle, a print layout, and
`Download CSV` (text cells that a spreadsheet could run as a formula are prefixed with `'`; amounts are exact decimals).
Invalid or reversed dates are corrected with a visible notice rather than an error. If accounts use more than one
currency a banner warns that amounts are **not converted**.

Health checks: **errors** are unbalanced transactions, transactions with no splits, and orphaned splits. **Warnings** are
money parked in `Imbalance-`/`Orphan-` accounts, missing receipt files, transactions in placeholder accounts, and value/quantity
mismatches. **Info** covers possible duplicates, transactions with a single (necessarily zero-value) split, and transactions with no payee.
Each check lists at most 100 findings but always shows the true total.

Not in scope: multi-currency conversion, closing entries, budgets, or comparing periods side by side.

## Use

```sh
# 1. Put a COPY of your SQLite book here (git-ignored, never committed):
cp ~/path/to/MyBook.sqlite.gnucash storage/gnucash/book.gnucash

# 2. Inspect it
docker compose run --rm app php artisan gnucash:info

# 3. Tests
docker compose run --rm app php artisan test

# 4. Serve
docker compose up        # http://localhost:8000
```

To use a book elsewhere without copying it, set `GNUCASH_BOOK_HOST` (a directory) and
`GNUCASH_DB_PATH` (the file inside it, as seen from the container, e.g. `/data/mybook.gnucash`).

## Independent write verification

Unit tests prove the code does what we think; these prove GnuCash-compatible output, on **copies**:

```sh
tools/verify/run.sh          # fixture book: piecash opens the PHP-written result; balances match hand-computed deltas
tools/verify/run.sh --real   # copy of your real book: every column of every written row has the same storage
                             # type as rows GnuCash itself wrote (NULL vs '' vs int vs text), old rows untouched
```

## How the tests work

`tools/oracle/` builds a small synthetic book with **piecash** inside a throwaway Python
container, and dumps what piecash computes (balances, registers, running totals) to
`tests/Fixtures/small.golden.json`. The PHP tests must reproduce those numbers exactly.
Both fixture files are committed, so you never need Python to run the suite. Regenerate with:

```sh
tools/oracle/run.sh
```

**Against your real book** (local only): `python3 tools/crosscheck.py storage/gnucash/book.gnucash storage/gnucash/crosscheck.json`
writes an independent stdlib-Python computation; `tests/Feature/RealBookTest.php` compares every balance and
every running-balance row to it. Those tests skip automatically when no real book is present.

Report numbers are checked the same way: `tools/oracle/generate_reports.py` builds a richer 91-transaction book
(`tests/Fixtures/reports.gnucash`) and records per-account as-of balances and per-range activity from piecash; the PHP
trial balance, income statement and balance sheet must reproduce them at 7 as-of dates and 7 ranges (including
year-boundary days). `tools/crosscheck.py` also emits per-year report figures for your real book.

Fixtures contain no real data. `*.gnucash` is git-ignored everywhere except `tests/Fixtures/`.

## Design notes

- **Balances use split *quantity*** (the account's own commodity), summed per denominator in SQL
  and combined exactly in PHP.
- **Dates**: `post_date` is stored as `YYYY-MM-DD 10:59:00` (UTC); we use the date part verbatim
  and never convert time zones.
- **Schema check is structural**, not by version number, so newer GnuCash releases keep working.
- **Register ordering** follows GnuCash's standard order: posted date, then transaction number
  (numeric when both are plain integers, else string; empty first), then entry time, description, GUID.
  This is implemented independently in PHP, in the piecash oracle and in `tools/crosscheck.py`, but it
  is *our reading* of GnuCash's rule: spot-check one busy day against the desktop app.
- **Receipts** are served only if the filename appears in the book's `assoc_uri` slots and resolves
  inside the receipts directory; non-image/PDF files download instead of rendering.
- The sidebar is rendered server-side on each page load (no JS framework, no build step).
