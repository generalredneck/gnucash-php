"""Build a richer synthetic book for the report tests, and dump piecash-read balances.

Outputs (committed, synthetic):  tests/Fixtures/reports.gnucash, reports.golden.json
golden.as_of[date][fullname]        = raw (debit-positive) own balance of the account on/before date
golden.ranges["from..to"][fullname] = raw sum of the account's splits posted from..to inclusive
Computed by iterating piecash splits (not by this project's code).
"""
import json
import sys
from datetime import date, datetime, timedelta
from decimal import Decimal

from piecash import Account, Split, Transaction, create_book, open_book

OUT, GOLDEN = sys.argv[1], sys.argv[2]
D = Decimal

with create_book(OUT, currency="USD", overwrite=True) as book:
    usd = book.default_currency
    root = book.root_account

    def acct(name, type_, parent, ph=False):
        return Account(name=name, type=type_, parent=parent, commodity=usd, placeholder=ph)

    assets = acct("Assets", "ASSET", root, True)
    cur = acct("Current Assets", "ASSET", assets, True)
    checking = acct("Checking", "BANK", cur)
    savings = acct("Savings", "BANK", cur)
    ar = acct("Accounts Receivable", "RECEIVABLE", assets)
    equip = acct("Equipment", "ASSET", assets)
    liabs = acct("Liabilities", "LIABILITY", root, True)
    card = acct("Credit Card", "CREDIT", liabs)
    loan = acct("Loan", "LIABILITY", liabs)
    income = acct("Income", "INCOME", root, True)
    sales = acct("Sales", "INCOME", income, True)
    cash_sales = acct("Cash Sales", "INCOME", sales)
    card_sales = acct("Card Sales", "INCOME", sales)
    interest = acct("Interest", "INCOME", income)
    expenses = acct("Expenses", "EXPENSE", root, True)
    food = acct("Food", "EXPENSE", expenses)
    supplies = acct("Supplies", "EXPENSE", expenses)
    util = acct("Utilities", "EXPENSE", expenses, True)
    electric = acct("Electric", "EXPENSE", util)
    water = acct("Water", "EXPENSE", util)
    rent = acct("Rent", "EXPENSE", expenses)
    unused = acct("Unused", "EXPENSE", expenses)
    equity = acct("Equity", "EQUITY", root, True)
    opening = acct("Opening Balances", "EQUITY", equity)
    contrib = acct("Owner Contribution", "EQUITY", equity)
    imbalance = acct("Imbalance-USD", "BANK", root)
    book.save()

    n = [0]

    def tx(day, desc, legs, num=""):
        n[0] += 1
        splits = [Split(account=a, value=D(v)) for a, v in legs]
        Transaction(currency=usd, description=desc, post_date=day, num=num,
                    enter_date=datetime(2026, 7, 1, 9, 0, 0) + timedelta(seconds=n[0]), splits=splits)

    # opening position
    tx(date(2025, 10, 1), "Opening balances", [(checking, "5000.00"), (savings, "2000.00"), (equip, "1200.00"), (loan, "-3000.00"), (opening, "-5200.00")])
    months = [(2025, 10), (2025, 11), (2025, 12), (2026, 1), (2026, 2), (2026, 3), (2026, 4), (2026, 5), (2026, 6)]
    for i, (y, m) in enumerate(months):
        k = i + 1
        tx(date(y, m, 2), "Rent", [(rent, "900.00"), (checking, "-900.00")])
        tx(date(y, m, 5), "Cash sales", [(checking, f"{300 + 25 * k}.50"), (cash_sales, f"-{300 + 25 * k}.50")])
        tx(date(y, m, 5), "Card sales", [(checking, f"{410 + 10 * k}.25"), (card_sales, f"-{410 + 10 * k}.25")])
        tx(date(y, m, 9), "Power co", [(electric, f"{80 + k}.10"), (card, f"-{80 + k}.10")])
        tx(date(y, m, 9), "Water co", [(water, f"{30 + k}.33"), (checking, f"-{30 + k}.33")])
        tx(date(y, m, 14), "Grocer", [(food, f"{120 + 3 * k}.07"), (card, f"-{120 + 3 * k}.07")])
        tx(date(y, m, 20), "Pay credit card", [(card, f"{150 + k}.00"), (checking, f"-{150 + k}.00")])
        tx(date(y, m, 25), "Move to savings", [(savings, "100.00"), (checking, "-100.00")])
        tx(date(y, m, 28), "Interest", [(savings, f"1.{k:02d}"), (interest, f"-1.{k:02d}")])
    # boundary days
    tx(date(2025, 12, 31), "NYE sale", [(checking, "77.77"), (cash_sales, "-77.77")], num="900")
    tx(date(2026, 1, 1), "NYD sale", [(checking, "88.88"), (cash_sales, "-88.88")], num="901")
    # 3-split, refund, A/R, equity movement, imbalance
    tx(date(2026, 2, 10), "Hardware run", [(supplies, "40.00"), (food, "12.50"), (checking, "-52.50")])
    tx(date(2026, 3, 3), "Return supplies", [(supplies, "-15.00"), (checking, "15.00")])
    tx(date(2026, 3, 8), "Invoice 17", [(ar, "600.00"), (cash_sales, "-600.00")])
    tx(date(2026, 4, 8), "Invoice 17 paid", [(checking, "600.00"), (ar, "-600.00")])
    tx(date(2026, 4, 15), "Owner put in cash", [(checking, "250.00"), (contrib, "-250.00")])
    tx(date(2026, 5, 20), "Unknown deposit", [(checking, "33.33"), (imbalance, "-33.33")])
    tx(date(2026, 6, 15), "Loan repayment", [(loan, "200.00"), (checking, "-200.00")])
    book.save()

AS_OF = ["2025-09-30", "2025-10-01", "2025-12-31", "2026-01-01", "2026-03-15", "2026-06-30", "2027-01-01"]
RANGES = [("2025-10-01", "2025-12-31"), ("2026-01-01", "2026-01-01"), ("2026-01-01", "2026-06-30"),
          ("2025-12-31", "2026-01-01"), ("2000-01-01", "2100-01-01"), ("2026-02-01", "2026-02-28"), ("2027-01-01", "2027-12-31")]

with open_book(OUT, readonly=True, open_if_lock=True) as book:
    accounts = sorted(book.accounts, key=lambda a: a.fullname)
    out = {"accounts": [{"fullname": a.fullname, "type": a.type, "placeholder": bool(a.placeholder)} for a in accounts],
           "transaction_count": len(book.transactions), "as_of": {}, "ranges": {}}

    def total(a, lo, hi):
        return sum((s.quantity for s in a.splits if lo <= s.transaction.post_date.isoformat() <= hi), D(0))

    for d in AS_OF:
        out["as_of"][d] = {a.fullname: str(total(a, "0000-01-01", d)) for a in accounts}
    for lo, hi in RANGES:
        out["ranges"][f"{lo}..{hi}"] = {a.fullname: str(total(a, lo, hi)) for a in accounts}
    json.dump(out, open(GOLDEN, "w"), indent=1, sort_keys=True)
    open(GOLDEN, "a").write("\n")
print("ok", OUT, GOLDEN)
