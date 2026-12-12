"""Build a synthetic GnuCash SQLite book with piecash and dump golden values.

Run via tools/oracle/run.sh. Outputs (committed, contain NO real data):
  tests/Fixtures/small.gnucash       - the SQLite book
  tests/Fixtures/small.golden.json   - what piecash computes for it
"""
import json
import sys
from functools import cmp_to_key
from datetime import date, datetime, timedelta
from decimal import Decimal

import piecash
from piecash import Account, Split, Transaction, create_book, open_book

OUT = sys.argv[1]  # path to .gnucash
GOLDEN = sys.argv[2]

D = Decimal


def gnc_order(a, b):
    """GnuCash 'standard order' for a register: posted date, then transaction number
    (numeric when both are numeric, otherwise string compare), then entry time, then
    description, then guid as a final deterministic tie-break."""
    ta, tb = a.transaction, b.transaction
    for x, y in ((ta.post_date.isoformat(), tb.post_date.isoformat()),):
        if x != y:
            return -1 if x < y else 1
    na, nb = ta.num or "", tb.num or ""
    if na != nb:
        if na.isdigit() and nb.isdigit():
            return -1 if int(na) < int(nb) else 1
        return -1 if na < nb else 1
    for x, y in ((ta.enter_date, tb.enter_date), (ta.description or "", tb.description or ""), (a.guid, b.guid)):
        if x != y:
            return -1 if x < y else 1
    return 0

with create_book(OUT, currency="USD", overwrite=True) as book:
    usd = book.default_currency
    root = book.root_account

    def acct(name, type_, parent, placeholder=False):
        return Account(name=name, type=type_, parent=parent, commodity=usd, placeholder=placeholder)

    assets = acct("Assets", "ASSET", root, True)
    current = acct("Current Assets", "ASSET", assets, True)
    checking = acct("Checking", "BANK", current)
    cash = acct("Cash", "CASH", current)
    liabs = acct("Liabilities", "LIABILITY", root, True)
    card = acct("Credit Card", "CREDIT", liabs)
    income = acct("Income", "INCOME", root, True)
    sales = acct("Sales", "INCOME", income)
    expenses = acct("Expenses", "EXPENSE", root, True)
    food = acct("Food", "EXPENSE", expenses)
    supplies = acct("Supplies", "EXPENSE", expenses)
    equity = acct("Equity", "EQUITY", root, True)
    opening = acct("Opening Balances", "EQUITY", equity)
    imbalance = acct("Imbalance-USD", "BANK", root)
    book.save()

    entered = [datetime(2026, 1, 20, 9, 0, 0)]

    def tx(day, desc, legs, num="", reconciled=(), memo=None, assoc=None):
        # distinct enter_date per transaction => deterministic same-day ordering
        entered[0] += timedelta(seconds=1)
        splits = []
        for i, (a, v) in enumerate(legs):
            s = Split(account=a, value=D(v), memo=(memo or "") if i == 0 else "")
            if i in reconciled:
                s.reconcile_state = "c"
            splits.append(s)
        t = Transaction(currency=usd, description=desc, post_date=day, enter_date=entered[0], num=num, splits=splits)
        if assoc:
            t["assoc_uri"] = assoc
        return t

    tx(date(2026, 1, 1), "Opening balance", [(checking, "1000.00"), (opening, "-1000.00")], reconciled={0})
    tx(date(2026, 1, 3), "Cash sale", [(cash, "250.00"), (sales, "-250.00")], num="101")
    tx(date(2026, 1, 3), "Cash sale", [(cash, "75.50"), (sales, "-75.50")])
    tx(date(2026, 1, 5), "Groceries", [(food, "42.17"), (card, "-42.17")], memo="weekly", assoc="receipt-1.jpg")
    tx(date(2026, 1, 5), "Deposit cash", [(checking, "300.00"), (cash, "-300.00")], reconciled={0, 1})
    # 3-split transaction
    tx(date(2026, 1, 9), "Costco", [(food, "60.00"), (supplies, "15.25"), (checking, "-75.25")])
    tx(date(2026, 1, 9), "Pay card", [(card, "42.17"), (checking, "-42.17")], reconciled={0})
    # lands in the Imbalance account (data-quality case)
    tx(date(2026, 1, 12), "Mystery deposit", [(checking, "19.99"), (imbalance, "-19.99")])
    # same day as another, to pin down ordering
    tx(date(2026, 1, 12), "Refund", [(food, "-5.00"), (checking, "5.00")])
    tx(date(2026, 1, 15), "Late numbered", [(food, "10.00"), (card, "-10.00")], num="10")
    tx(date(2026, 1, 15), "Early numbered", [(food, "9.00"), (card, "-9.00")], num="9")
    book.save()

with open_book(OUT, readonly=True, open_if_lock=True) as book:
    out = {"accounts": [], "registers": {}, "transaction_count": 0, "split_count": 0}
    out["transaction_count"] = len(book.transactions)
    out["split_count"] = len(book.splits)
    for a in sorted(book.accounts, key=lambda a: a.fullname):
        out["accounts"].append({
            "guid": a.guid,
            "fullname": a.fullname,
            "type": a.type,
            "placeholder": bool(a.placeholder),
            "split_count": len(a.splits),
            "balance_raw": str(a.get_balance(recurse=False, natural_sign=False)),
            "balance_natural": str(a.get_balance(recurse=False, natural_sign=True)),
            "balance_raw_recursive": str(a.get_balance(recurse=True, natural_sign=False)),
            "balance_natural_recursive": str(a.get_balance(recurse=True, natural_sign=True)),
        })
        if a.splits:
            run = D(0)
            rows = []
            for s in sorted(a.splits, key=cmp_to_key(gnc_order)):
                run += s.value
                rows.append({
                    "date": s.transaction.post_date.isoformat(),
                    "description": s.transaction.description,
                    "num": s.transaction.num,
                    "memo": s.memo,
                    "value": str(s.value),
                    "reconcile": s.reconcile_state,
                    "running": str(run),
                    "split_count": len(s.transaction.splits),
                })
            out["registers"][a.fullname] = rows
    with open(GOLDEN, "w") as f:
        json.dump(out, f, indent=2, sort_keys=True)
        f.write("\n")
print("ok:", OUT, GOLDEN)
