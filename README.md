# gnucash-php

A web ledger for GnuCash books stored in **SQLite** (File → Save As → sqlite3 in GnuCash).
Laravel 12, PHP 8.4, run entirely in Docker. XML books are not supported: convert a *copy*.

## Status: Phases 0-3 complete, plus the split editor, receipt attach, the account editor, CSV import, reconciliation and login

Phase 3 adds the report and health pages below (read-only). Phase 2 (editing) adds:

| Feature | Notes |
|---|---|
| New / edit / delete | inline row editor; Enter saves, Esc cancels; payee and category autocomplete; known payees pre-fill category and amount |
| Cleared toggle | click the cleared mark (n ↔ c); reconciled (y) is left to GnuCash |
| Scope | same-currency transactions with any number of splits. Reconciled, multi-currency and stock transactions stay read-only ("edit in GnuCash") |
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

### Split transactions

`＋ New split transaction`, or `Split…` on any row, opens an editor with one line per split: account, memo, debit, credit.

- A live tally shows `Balanced` or `Out of balance by X`; **⚖** puts the remainder on a line. Saving requires debits to equal credits **exactly**.
- Every account must use the same currency and decimal scale. Blank lines are ignored; at least two are needed; at most 100.
- Editing keeps each surviving split's identity (cleared state, action, notes); removed splits are deleted, new lines are added.
- A transaction with a reconciled (`y`) split, or one whose value differs from its quantity (multi-currency, stock), is refused with a reason.

### Accounts (add / rename / hide)

**Accounts** in the top bar lists the whole tree; every register also has `✎ Account` and `＋ Sub-account` links. Saving reloads the page so the sidebar shows the change.

| | |
|---|---|
| New account | parent (or top level), type, name, optional code and description, placeholder and hidden flags |
| Types | Asset, Bank, Cash, Receivable, Credit card, Liability, Payable, Equity, Income, Expense. The type menu narrows to what GnuCash allows under the chosen parent (an expense goes under an expense, a bank under an asset, and so on); any type may sit at the top level |
| Currency | inherited from the parent; a top-level account takes the book's own currency. Stock, fund and trading accounts stay in GnuCash |
| Names | no `:` (it separates parent from child); no two siblings may share a name, ignoring case, because transactions pick their category by full name |
| Edit | name, code, description, hidden, placeholder. A placeholder cannot hold transactions, so an account that has any cannot be made one |
| **Not here** | moving an account, changing its type or currency, and deleting. Each changes every report or has to decide what happens to the transactions, so they stay in GnuCash |
| Storage | like GnuCash's own rows: `''` not NULL, `commodity_scu` = the currency's fraction (100), and the placeholder/hidden flags written as **both** the column and a `placeholder`/`hidden` slot `true` (the slot is removed when the flag is cleared). Same lock, backup and all-or-nothing rules as every write; the name, parent and placeholder checks are repeated under the lock |

Your book's `import-map-bayes/…` slots on accounts are GnuCash's learned CSV/OFX category suggestions. They are left untouched.

### Receipts (attach / replace / remove)

Every row has a paperclip control when editing is on (it uploads with the ordinary form, no JavaScript framework).

| | |
|---|---|
| Accepted | PDF, JPEG, PNG, GIF, WebP, detected from the file's **content**, never its name or declared type; images must decode with non-zero size |
| Limit | 15 MB (`GNUCASH_RECEIPT_MAX_KB`); the server's own cap is set in `compose.yaml` and an oversize upload gets the same plain message |
| Names | generated as `YYYYMMDD-payee.ext` from the transaction (your upload's name is discarded); a clash gets `-2`, `-3`, ... |
| Never overwritten | a file is created exclusively, and a name the book already points at (even if its file is missing) is never reused |
| Link | stored as an `assoc_uri` slot holding the bare file name, exactly as GnuCash stores it; one per transaction |
| Replace | points the transaction at the new file; **the old file stays** in the folder |
| Remove | removes the link only; **no file is ever deleted** |
| Safety | the same lock, backup and all-or-nothing rules as any edit; the file is placed only after those pass, and removed again if the database write fails |

The receipts folder is mounted **read-write** in `compose.yaml`. To have desktop GnuCash see uploads, set
`GNUCASH_RECEIPTS_HOST` to the folder GnuCash uses for its attachments (the default is a private copy under `storage/gnucash/receipts`).
A change of the server command in `compose.yaml` needs `docker compose up -d --force-recreate`.

**Security:** the app has no login and can write to your book. `compose.yaml` publishes it on
`127.0.0.1` only. Do not expose it on a network without adding authentication.

**Do not** run desktop GnuCash on the same book while editing here; GnuCash caches the book and
would not see (or could overwrite) changes made by this app.

### CSV import

**Import** in the top bar (or **⇪ Import CSV** on a register) follows GnuCash's own import assistant, in the same order:

1. **Select a file.** Only the file is asked for here.
2. **Layout page.** Pick the **Settings** (saved layouts, "No Settings" to start fresh) and the **Account** the lines go into, then say how the file is laid out: separator, lines to skip at the top and bottom, date format, decimal mark, and what each column is (Date, Description, Amount, Amount (negated), Deposit, Withdrawal, Number, Memo, Transaction ID, Other account, Balance, Notes, or Ignore). Several amount columns are added together; negated and Withdrawal columns are subtracted. With no saved settings the page guesses from the header words and the shape of the cells. Choosing a saved setting also fills in its account.
3. **Review.** Every line is shown with what will happen to it, and you can change any of it before anything is written:
   - **New**: will be added. The category (the other account) is suggested from how similar lines were filed before (the account's own history plus what GnuCash learned in its `import-map-bayes` entries, with the direction of the money counting a little); you can overtype it, or fill every empty one at once.
   - **Already in book**: same amount, a few days either way (`GNUCASH_IMPORT_MATCH_DAYS`, default 4) and a similar description. The default is to leave it, or to mark the existing transaction cleared if it is not yet. One existing transaction matches at most one line.
   - **Possible duplicate**: same amount and date window but a different description. Added by default, flagged so you can choose "Mark cleared" instead.
   - **Imported before**: the line's id (`online_id`) is already on a split in the account, so a second import of the same file, or of an overlapping one, does not double up.
   - **Problem** / **Nothing to import**: unreadable dates or amounts, headings, summary lines. These are never imported.
4. **Import** backs the book up, then writes every chosen line in one all-or-nothing change. The lines come out as ordinary two-split transactions (`date-posted` slot, post date `10:59:00`, `online_id` slot on the imported-into split); matched lines get the cleared flag and the same id. Reconciled splits are never changed, and anything edited since the preview aborts the import with a message. The result is shown on the account's register.

**Saved settings.** *Save settings* stores the layout (and the account) under a name in `storage/app/private/import/presets.json`, outside the book. To bring in the ones you made in GnuCash, upload its state file for the book on the Import page: `<book name>.gnucash.gcm` in `~/.local/share/gnucash/books/` (Flatpak: `~/.var/app/org.gnucash.GnuCash/data/gnucash/books/`). Only the `Import csv,transaction - <name>` groups are read; nothing else in the file is kept. Settings using fixed-width columns or multi-split mode are skipped, with the reason. GnuCash's date-format menu (y-m-d, d-m-y, m-d-y) and its "lines to skip" (blank lines count) are honoured exactly.

**Limits.** Two-split transactions only (this account against one other); no multi-split or stock/multi-currency import; encodings UTF-8, UTF-16 and Windows-1252; 5 MB and 2,000 lines per file (`GNUCASH_IMPORT_MAX_KB`, `GNUCASH_IMPORT_MAX_ROWS`). The `online_id` slot is a string slot on the split, the same layout as GnuCash's other string slots, but GnuCash's own CSV importer does not write one, so there is no GnuCash-written example to compare it with. Uploaded files are kept for a day under `storage/app/private/import/files/` and then deleted.

### Reconciliation

Open **✓ Reconcile** on any account register (a non-placeholder account held in a currency) to match it against a statement, the way
GnuCash's Reconcile window does:

1. Enter the **statement date** and the **ending balance**. Transactions dated after the statement date are hidden.
2. Tick what appears on the statement. Cleared (`c`) items start ticked. Debits and credits sit in two panes with the labels for the
   account type (Deposits/Withdrawals, Payments/Charges, ...). The starting balance is the sum of what is already reconciled (`y`).
3. The **Difference** updates as you tick. A credit card or other credit-natured account is typed as the statement shows it, so the
   amount owed is positive.
4. **Finish reconciliation** is enabled only at a zero difference with something ticked. It marks the ticked splits `y`, dated the
   statement date, and leaves everything else exactly as it was (it never un-clears anything).
   **Save progress** moves ticked items `n`→`c` and un-ticked cleared items dated on or before the statement date back to `n`, so you
   can stop and carry on later. It does not need an ending balance.

The browser does the arithmetic for the live difference (`public/js/reconcile.js`, integer minor units, tested with `node --test tests/js`),
but the server re-checks everything and is the only writer: the ticked splits must be unreconciled splits of this account dated on or
before the statement date, the difference must really be zero, and a token over the page's data refuses a page that went stale.
Nothing is written to account `reconcile-info` slots, and a reconciled split can only be changed back in GnuCash. Stocks, funds and
multi-currency accounts are refused.

### Login

One password protects the whole app (there are no user accounts), and it fails closed: while login is on and no password is set, every
page shows a "set a password" notice instead of your book. Login is **on by default**.

```
docker compose run --rm app php artisan gnucash:set-password      # asks twice; at least 12 characters, at most 72 bytes
```

This stores a bcrypt hash in `.env` as `GNUCASH_PASSWORD_HASH` (single-quoted, because the hash is full of `$` signs; `--print` prints
it instead, for a secrets manager). Changing the password logs out every session. `GNUCASH_AUTH=false` turns login off.

- **Everything is behind it:** pages, form posts, receipt downloads and Livewire calls. A Livewire call from a page whose login has
  expired gets the "page expired" prompt and ends up on the login page. The login page itself shows nothing from the book.
- **Guessing:** 5 wrong passwords a minute per address, then it refuses even the right one until the minute is up. Pick a long
  passphrase; that is what protects you, not the throttle.
- **Sessions:** the session id is replaced on login and logout, the cookie is `HttpOnly` and `SameSite=Lax`, and a login lapses
  after `SESSION_LIFETIME` idle minutes or `GNUCASH_AUTH_MAX_MINUTES` (default 12 hours) in total. After login it returns only to a
  page on this site. Pages are sent `no-store`, so the back button after logging out shows nothing.
- **Still plain HTTP, localhost by default:** the password and the session cookie cross the network unencrypted. The port is still
  bound to `127.0.0.1`. To use the app from another machine, put a TLS reverse proxy or a VPN/SSH tunnel in front, and only then set
  `APP_BIND`. On a network also set `APP_DEBUG=false` (debug pages leak code and settings), `SESSION_SECURE_COOKIE=true`, and behind a
  proxy `TRUSTED_PROXIES`. The login does not replace TLS, and there is no HSTS because the app cannot know whether it sits behind it.
- **What it is not:** one shared password, with no two-factor, no per-person audit trail and no password-reset flow (re-run the
  command). That is proportionate for a single person's ledger and not for a team.

### Phase 3: reports and health (read-only)

| Page | What it does |
|---|---|
| `/reports/income-statement` | income and expenses between two dates (inclusive), with subtotals per parent account and net income |
| `/reports/balance-sheet` | assets, liabilities, equity as of a date. Net income not yet closed to equity is shown as its own line so the sheet balances: assets = liabilities + equity + net income |
| `/reports/trial-balance` | every account with a balance as a debit or credit; debit and credit totals must match |
| `/health` | ten data-quality checks, each linking to the transaction in the register (see below). A summary card is on the overview |

On the income statement and balance sheet, parent accounts are an accordion: each parent row shows its subtotal and a chevron that opens its sub-accounts (top heading open, everything beneath it collapsed the first time; *Expand all* / *Collapse all* above the table). Which parents you opened or closed is remembered in this browser, so re-running a report with other dates, or coming back tomorrow, keeps your view. If a parent also has transactions of its own, an italic "X itself" row appears when it is open so the rows beneath always add up to the subtotal. Without JavaScript, and when printing, everything is shown.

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
node --test tests/js          # the browser-side reconcile arithmetic (needs Node 20+ on the host)

# 4. Serve
docker compose up        # http://localhost:8000
```

To use a book elsewhere without copying it, set `GNUCASH_BOOK_HOST` (a directory) and
`GNUCASH_DB_PATH` (the file inside it, as seen from the container, e.g. `/data/mybook.gnucash`).

## Independent write verification

Unit tests prove the code does what we think; these prove GnuCash-compatible output, on **copies**:

```sh
tools/verify/run.sh          # fixture book: piecash opens the PHP-written result (including split transactions, receipt
                             # links and new/renamed/hidden accounts); balances match hand-computed deltas
tools/verify/run.sh --real   # copy of your real book: every column of every written row has the same storage
                             # type as rows GnuCash itself wrote (NULL vs '' vs int vs text), old rows untouched; account flag slots are
                             # row-for-row identical to GnuCash's placeholder slots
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
- **Oversize uploads:** PHP discards the body of a POST over `post_max_size` before Laravel's session starts, so a flashed
  message would be lost. The redirect carries a fixed code in the URL instead (`?receipt_problem=too_large`); only that exact
  code is honoured, and no text is ever read from the URL. The server also runs with `display_errors=0`: PHP's own startup
  warning would otherwise be printed first and stop the redirect's headers (and cookies) from being sent.
- The sidebar is rendered server-side on each page load (no JS framework, no build step).
- **Register stripes:** every second transaction is marked `alt` on its `<tbody>` by the server (each transaction, with its split
  lines, is one `<tbody>`, so row-based CSS would stripe the wrong thing), so the pattern follows the visible order after filtering,
  sorting, paging or deleting, and does not shift when the add-row editor opens. The colors are theme variables in
  `public/css/ledger.css` (`--stripe`, `--hover`); split detail lines are a shade darker than their own row. The muted text color
  was darkened a little (`--muted`) so memos and the Num column keep at least 4.5:1 contrast on the stripe, the hover color and the
  detail tint. Tests: `tests/Feature/RegisterStripingTest.php`.
- **Remembered accordions** (sidebar tree and statements): `public/js/open-state.js` keeps an `id -> 0|1` map per feature in
  `localStorage` (`gnucash-php.sidebar.v1`, `gnucash-php.statements.v1`). It stores only account ids and 0/1, validates everything
  it reads back (junk, odd keys and oversized maps are dropped), and quietly forgets where storage is blocked. It is per browser,
  not per login or per book, and holds nothing sensitive. The sidebar's open/closed state is a `data-open` attribute that CSS
  acts on, set by `sidebar.js` right after the tree is parsed, so the remembered view shows from the first paint with no flicker.
  The path to the account you are viewing is always open (that reveal is not stored as a choice). *Collapse all* in the sidebar
  collapses literally everything; the next account you open reveals its own path again. Clear the memory with
  `localStorage.clear()` in the browser console. Tests: `node --test tests/js` and `tests/Feature/SidebarTreeTest.php`.
