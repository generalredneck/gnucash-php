"""Independent checks on a book that the PHP writer modified.

  fixture mode: piecash opens the result; every transaction balances; account balances equal
                golden + hand-computed deltas; slots/dates/reconcile fields look right.
  real mode:    every column of every row the PHP code wrote has the same SQLite storage type
                as rows GnuCash itself wrote in the pristine copy (NULL vs '' vs int vs text).
"""
import json
import re
import sqlite3
import sys
import warnings
from collections import defaultdict
from decimal import Decimal

warnings.filterwarnings("ignore")
mode, book, pristine, meta_path = sys.argv[1:5]
meta = json.load(open(meta_path))
problems = []


def check(cond, msg):
    if not cond:
        problems.append(msg)


c = sqlite3.connect(f"file:{book}?mode=ro", uri=True)

if mode == "fixture":
    import piecash

    golden = json.load(open("/fixtures/small.golden.json"))
    expected = {a["fullname"]: Decimal(a["balance_raw"]) for a in golden["accounts"]}
    # Hand-computed effect of the scenario (independent of the PHP code):
    #  t1 Hardware: Checking -25.00 -> edited to -27.50, category Supplies -> Food
    #  t2 Farmers market: Cash +80.00, Sales -80.00
    #  deleted "Mystery deposit": Checking +19.99 removed, Imbalance-USD -19.99 removed
    #  t3 "Big shop" (3 splits): Checking -100.00, Food +60.00, Supplies +40.00
    #  "Costco" (existing 3-split) edited: Checking -75.25 -> -90.00 (-14.75), new Cash line +14.75
    for k, d in {
        "Assets:Current Assets:Checking": Decimal("-27.50") - Decimal("19.99") - Decimal("100.00") - Decimal("14.75"),
        "Expenses:Food": Decimal("27.50") + Decimal("60.00"),
        "Expenses:Supplies": Decimal("40.00"),
        "Assets:Current Assets:Cash": Decimal("80.00") + Decimal("14.75"),
        "Income:Sales": Decimal("-80.00"),
        "Imbalance-USD": Decimal("19.99"),
    }.items():
        expected[k] += d

    with piecash.open_book(book, readonly=True, open_if_lock=True) as b:
        for a in b.accounts:
            got = a.get_balance(recurse=False, natural_sign=False)
            check(got == expected[a.fullname], f"balance {a.fullname}: piecash={got} expected={expected[a.fullname]}")
        check(len(b.transactions) == golden["transaction_count"] + 3 - 1, f"transaction count {len(b.transactions)}")
        for t in b.transactions:
            check(sum(s.value for s in t.splits) == 0, f"unbalanced tx {t.description}")
            check(len(t.splits) >= 2, f"short tx {t.description}")
        by = {t.description: t for t in b.transactions}
        check("Mystery deposit" not in by, "deleted transaction still present")
        h = by["Hardware"]
        check(h.post_date.isoformat() == "2026-02-05", f"edited date: {h.post_date}")
        check({s.account.fullname for s in h.splits} == {"Assets:Current Assets:Checking", "Expenses:Food"}, "edited category")
        f = by["Farmers market"]
        check(f.num == "12", "num")
        cash = [s for s in f.splits if s.account.fullname.endswith("Cash")][0]
        check(cash.reconcile_state == "c", "cleared flag")
        check(cash.memo == "booth", "memo")

        # split transactions
        big = by["Big shop"]
        check(len(big.splits) == 3, f"Big shop splits: {len(big.splits)}")
        check({s.account.fullname: (s.value, s.memo) for s in big.splits} == {
            "Assets:Current Assets:Checking": (Decimal("-100.00"), "card"),
            "Expenses:Food": (Decimal("60.00"), "groceries"),
            "Expenses:Supplies": (Decimal("40.00"), ""),
        }, "Big shop lines")
        check(big.post_date.isoformat() == "2026-02-10", "Big shop date")
        check(big.currency.mnemonic == "USD", "Big shop currency")
        costco = by.get("Costco run")
        check(costco is not None, "edited Costco transaction missing")
        if costco is not None:
            check({s.account.fullname: s.value for s in costco.splits} == {
                "Assets:Current Assets:Checking": Decimal("-90.00"), "Expenses:Food": Decimal("60.00"),
                "Expenses:Supplies": Decimal("15.25"), "Assets:Current Assets:Cash": Decimal("14.75"),
            }, "edited Costco lines")
            check(all(s.quantity == s.value for s in costco.splits), "Costco value != quantity")
        check("Costco" not in by, "old Costco description still present")

        # receipts, as piecash reads them
        import os

        rc = meta["receipts"]
        def link(t):
            try:
                return t["assoc_uri"].value      # piecash returns a Slot object
            except KeyError:
                return None
        check(link(h) is None, f"detached receipt still linked: {link(h)}")
        check(link(f) == rc["t2b"], f"replaced receipt: piecash={link(f)} expected={rc['t2b']}")
        check(link(big) == rc["t3"], f"split-transaction receipt: {link(big)}")
        check(link(by["Groceries"]) == "receipt-1.jpg", "fixture's own receipt link disturbed")
        on_disk = set(os.listdir("/v/receipts"))
        check(on_disk == {rc["t1"], rc["t2a"], rc["t2b"], rc["t3"]}, f"receipt files on disk: {sorted(on_disk)}")
        for key, sig in (("t1", b"\x89PNG"), ("t2a", b"%PDF-"), ("t2b", b"\x89PNG"), ("t3", b"\xff\xd8\xff")):
            check(open(f"/v/receipts/{rc[key]}", "rb").read(8).startswith(sig), f"{rc[key]} content does not match its extension")
        check(all(re.fullmatch(r"\d{8}-[a-z0-9-]+\.(pdf|png|jpg)", n) for n in on_disk), f"unexpected file names {sorted(on_disk)}")
    # one assoc_uri slot per transaction, none dangling
    check(c.execute("select count(*) from (select obj_guid from slots where name='assoc_uri' group by obj_guid having count(*)>1)").fetchone()[0] == 0, "more than one assoc_uri on a transaction")
    # the edited Costco transaction kept the identity of the splits that survived the edit
    pc = sqlite3.connect(f"file:{pristine}?mode=ro", uri=True)
    old = {r[0] for r in pc.execute("select guid from splits where tx_guid=?", (meta["costco"],))}
    now = {r[0] for r in c.execute("select guid from splits where tx_guid=?", (meta["costco"],))}
    check(old <= now and len(now) == len(old) + 1, f"Costco split identity: old={len(old)} now={len(now)} kept={len(old & now)}")
    # slot consistency: exactly one date-posted per transaction, equal to post_date
    for guid, pd in c.execute("select guid, post_date from transactions"):
        rows = c.execute("select gdate_val from slots where obj_guid=? and name='date-posted'", (guid,)).fetchall()
        check(len(rows) == 1, f"tx {guid}: {len(rows)} date-posted slots")
        if len(rows) == 1:
            check(rows[0][0] == pd[:10].replace("-", ""), f"tx {guid}: slot {rows[0][0]} != post_date {pd}")
    check(c.execute("select count(*) from slots where obj_guid not in (select guid from transactions union select guid from accounts union select guid from splits union select guid from books)").fetchone()[0] == 0, "orphan slots")
    check(c.execute("select count(*) from splits where tx_guid not in (select guid from transactions)").fetchone()[0] == 0, "orphan splits")
    check(c.execute("select count(*) from gnclock").fetchone()[0] == 0, "lock row left behind")

else:  # real: storage-type conformance against rows GnuCash wrote
    p = sqlite3.connect(f"file:{pristine}?mode=ro", uri=True)
    old_tx = {r[0] for r in p.execute("select guid from transactions")}
    old_split = {r[0] for r in p.execute("select guid from splits")}

    def types(conn, table, where="", params=()):
        cols = [r[1] for r in conn.execute(f"pragma table_info({table})")]
        out = defaultdict(set)
        for row in conn.execute(f"select {','.join('typeof('+x+')' for x in cols)} from {table} {where}", params):
            for col, t in zip(cols, row):
                out[col].add(t)
        return out

    new_tx = [g for (g,) in c.execute("select guid from transactions") if g not in old_tx]
    check(len(new_tx) == 3, f"expected 3 surviving new transactions, found {len(new_tx)}")
    check(c.execute("select count(*) from splits where tx_guid=?", (meta["t4"],)).fetchone()[0] == 4, "edited split transaction should have 4 splits")
    check(c.execute("select count(*) from transactions where guid=? and post_date='2026-12-16 10:59:00' and num='9'", (meta["t4"],)).fetchone()[0] == 1, "edited split transaction header")
    check(c.execute("select string_val from slots where obj_guid=? and name='assoc_uri'", (meta["t4"],)).fetchone() == (meta["receipt"],), "receipt link on the split transaction")
    check(meta["deleted"] not in {g for (g,) in c.execute("select guid from transactions")}, "deleted tx survived")
    marks = ",".join("?" * len(new_tx))

    for table, where, newwhere, newp in [
        ("transactions", "", f"where guid in ({marks})", new_tx),
        ("splits", "", f"where tx_guid in ({marks})", new_tx),
    ]:
        gnucash, php = types(p, table), types(c, table, newwhere, newp)
        for col, ts in php.items():
            check(ts <= gnucash[col], f"{table}.{col}: PHP wrote {sorted(ts)}, GnuCash wrote {sorted(gnucash[col])}")

    for name in ("date-posted", "assoc_uri"):
        gnucash = types(p, "slots", "where name=?", (name,))
        php = types(c, "slots", f"where name=? and obj_guid in ({marks})", (name, *new_tx))
        for col, ts in php.items():
            check(ts <= gnucash[col], f"slots[{name}].{col}: PHP {sorted(ts)} vs GnuCash {sorted(gnucash[col])}")

    # value formats
    for g, num, post, enter in c.execute(f"select guid,num,post_date,enter_date from transactions where guid in ({marks})", new_tx):
        check(re.fullmatch(r"\d{4}-\d\d-\d\d 10:59:00", post) is not None, f"post_date format {post}")
        check(re.fullmatch(r"\d{4}-\d\d-\d\d \d\d:\d\d:\d\d", enter) is not None, f"enter_date format {enter}")
    for rs, rd in c.execute(f"select reconcile_state, reconcile_date from splits where tx_guid in ({marks})", new_tx):
        check(rs in ("n", "c"), f"reconcile_state {rs}")
        check((rs == "n") == (rd == "1970-01-01 00:00:00"), f"reconcile_date {rd} for state {rs}")
    # every tx balances, GnuCash-style integer arithmetic
    for g in new_tx:
        check(c.execute("select sum(value_num) from splits where tx_guid=?", (g,)).fetchone()[0] == 0, f"unbalanced {g}")
    # the pre-existing data is untouched
    check({g for (g,) in c.execute("select guid from splits") if g in old_split} == old_split, "pre-existing split rows changed/removed")
    check(c.execute("select count(*) from gnclock").fetchone()[0] == p.execute("select count(*) from gnclock").fetchone()[0], "gnclock rows differ from pristine")
    check(c.execute("pragma integrity_check").fetchone()[0] == "ok", "sqlite integrity_check")

print("PROBLEMS:" if problems else "ALL CHECKS PASSED", *problems, sep="\n  ")
sys.exit(1 if problems else 0)
