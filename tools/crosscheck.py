"""Independent re-computation of per-account balances and register running balances
straight from the SQLite book (stdlib only; read-only). Writes JSON next to the book
(git-ignored) for tests/Feature/RealBookTest.php to compare against the PHP code.

    python3 tools/crosscheck.py storage/gnucash/book.gnucash storage/gnucash/crosscheck.json
"""
import json
import sqlite3
import sys
from fractions import Fraction
from functools import cmp_to_key

db, out = sys.argv[1], sys.argv[2]
c = sqlite3.connect(f"file:{db}?mode=ro", uri=True)

root, tmpl = c.execute("select root_account_guid, root_template_guid from books").fetchone()
acc = {g: (n, p, t) for g, n, p, t in c.execute("select guid,name,parent_guid,account_type from accounts")}

def under(g, top):
    while g:
        if g == top:
            return True
        g = acc[g][1] if g in acc else None
    return False

def full(g):
    parts = []
    while g and g != root:
        parts.append(acc[g][0])
        g = acc[g][1]
    return ":".join(reversed(parts))

visible = {g for g in acc if g not in (root, tmpl) and not under(g, tmpl)}

tx = {g: (num or "", pd[:10], ed, desc or "") for g, num, pd, ed, desc in
      c.execute("select guid,num,post_date,enter_date,description from transactions")}

def cmp(a, b):  # a, b = (date, num, enter, desc, guid)
    if a[0] != b[0]:
        return -1 if a[0] < b[0] else 1
    if a[1] != b[1]:
        if a[1].isdigit() and b[1].isdigit():
            return -1 if int(a[1]) < int(b[1]) else 1
        return -1 if a[1] < b[1] else 1
    for x, y in zip(a[2:], b[2:]):
        if x != y:
            return -1 if x < y else 1
    return 0

by_acc = {}
for sg, txg, ag, qn, qd in c.execute("select guid,tx_guid,account_guid,quantity_num,quantity_denom from splits"):
    num, d, ed, desc = tx[txg]
    by_acc.setdefault(ag, []).append(((d, num, ed, desc, sg), Fraction(qn, qd), txg))

result = {}
for g in visible:
    rows = sorted(by_acc.get(g, []), key=cmp_to_key(lambda x, y: cmp(x[0], y[0])))
    run, series = Fraction(0), []
    for key, q, txg in rows:
        run += q
        series.append([key[4], f"{run.numerator}/{run.denominator}"])
    result[full(g)] = {"guid": g, "type": acc[g][2], "count": len(rows),
                       "balance": f"{run.numerator}/{run.denominator}", "series": series}

total = sum(Fraction(v["balance"]) for v in result.values())

# ---- report oracle: raw (debit-positive) own balances by date, section totals from GnuCash's own type list
SECTION = {"ASSET": "asset", "BANK": "asset", "CASH": "asset", "STOCK": "asset", "MUTUAL": "asset", "RECEIVABLE": "asset",
           "LIABILITY": "liability", "CREDIT": "liability", "PAYABLE": "liability",
           "EQUITY": "equity", "INCOME": "income", "EXPENSE": "expense"}

splits = [(tx[txg][1], ag, Fraction(qn, qd)) for txg, ag, qn, qd in
          c.execute("select tx_guid,account_guid,quantity_num,quantity_denom from splits") if ag in visible]
dates = sorted({d for d, _, _ in splits})
years = sorted({int(d[:4]) for d in dates})

def own(lo, hi):
    m = {}
    for d, ag, q in splits:
        if lo <= d <= hi:
            m[ag] = m.get(ag, Fraction(0)) + q
    return m

def sections(m):
    t = {}
    for ag, q in m.items():
        k = SECTION.get(acc[ag][2], "other")
        t[k] = t.get(k, Fraction(0)) + q
    return {k: f"{v.numerator}/{v.denominator}" for k, v in t.items()}

def fr(x):
    return f"{x.numerator}/{x.denominator}"

reports = {"first": dates[0] if dates else None, "last": dates[-1] if dates else None, "as_of": {}, "ranges": {}}
for y in years:
    d = f"{y}-12-31"
    m = own("0000-01-01", d)
    reports["as_of"][d] = {"sections": sections(m),
                           "debits": fr(sum((v for v in m.values() if v > 0), Fraction(0))),
                           "credits": fr(-sum((v for v in m.values() if v < 0), Fraction(0))),
                           "own": {full(ag): fr(v) for ag, v in m.items() if v != 0}}
    r = own(f"{y}-01-01", d)
    reports["ranges"][f"{y}-01-01..{d}"] = {"sections": sections(r), "own": {full(ag): fr(v) for ag, v in r.items() if v != 0}}
m = own("0000-01-01", "9999-12-31")
reports["as_of"]["latest"] = {"sections": sections(m), "debits": fr(sum((v for v in m.values() if v > 0), Fraction(0))),
                              "credits": fr(-sum((v for v in m.values() if v < 0), Fraction(0))),
                              "own": {full(ag): fr(v) for ag, v in m.items() if v != 0}}

json.dump({"accounts": result, "grand_total": f"{total.numerator}/{total.denominator}",
           "transactions": len(tx), "reports": reports}, open(out, "w"))
print(f"{len(result)} accounts, {len(tx)} transactions, grand total {total}")
