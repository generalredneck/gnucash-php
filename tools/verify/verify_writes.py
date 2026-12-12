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


def reconcile_checks():
    # reconciliation: exactly the ticked splits became y, dated the statement date, and nothing else changed state
    rc = meta["reconcile"]
    pc0 = sqlite3.connect(f"file:{pristine}?mode=ro", uri=True)
    cleared_by_import = set(meta["import"]["cleared"])
    was = dict(pc0.execute("select guid, reconcile_state from splits"))
    now = {g: (st, rd) for g, st, rd in c.execute("select guid, reconcile_state, reconcile_date from splits")}
    for g in rc["guids"]:
        check(now[g] == ("y", rc["date"] + " 10:59:00"), f"reconciled split {g}: {now[g]}")
    # splits that existed before and still do (an earlier step may have deleted some), whose state differs
    changed = {g for g, st in was.items() if g in now and now[g][0] != st}
    check(rc["guids"] and set(rc["guids"]) <= changed | {g for g in rc["guids"] if was.get(g) == "y"}, "reconciled splits did not change state")
    others = {g for g in changed if g not in set(rc["guids"]) and g not in cleared_by_import}      # the import marked one split cleared
    check(not others, f"{len(others)} splits changed state that were not reconciled")
    check(c.execute("select count(*) from splits where reconcile_state='y' and reconcile_date != ?", (rc["date"] + " 10:59:00",)).fetchone()[0] == 0, "a reconciled split has another date")
    # a statement balances: the reconciled total equals the ending balance that was entered, in the account's sign
    tot = c.execute("select sum(quantity_num) from splits where account_guid=? and reconcile_state='y'", (rc["account"],)).fetchone()[0]
    is_credit = c.execute("select account_type from accounts where guid=?", (rc["account"],)).fetchone()[0] in ("LIABILITY", "PAYABLE", "CREDIT", "INCOME", "EQUITY")
    check(Decimal(tot) / 100 * (-1 if is_credit else 1) == Decimal(rc["ending"]), f"reconciled total {tot} vs ending {rc['ending']}")



if mode == "fixture":
    import piecash

    golden = json.load(open("/fixtures/small.golden.json"))
    expected = {a["fullname"]: Decimal(a["balance_raw"]) for a in golden["accounts"]}
    FOOD = "Expenses:Dining"                      # the scenario renames Expenses:Food at the very end
    expected[FOOD] = expected.pop("Expenses:Food")
    for new in ("Vehicles", "Vehicles:Tires", "Assets:Savings", "Expenses:Old stuff", "Final name"):
        expected[new] = Decimal("0")
    # Hand-computed effect of the scenario (independent of the PHP code):
    #  t1 Hardware: Checking -25.00 -> edited to -27.50, category Supplies -> Food
    #  t2 Farmers market: Cash +80.00, Sales -80.00
    #  deleted "Mystery deposit": Checking +19.99 removed, Imbalance-USD -19.99 removed
    #  t3 "Big shop" (3 splits): Checking -100.00, Food +60.00, Supplies +40.00
    #  "Costco" (existing 3-split) edited: Checking -75.25 -> -90.00 (-14.75), new Cash line +14.75
    for k, d in {
        #  CSV import: "Imported coffee" Checking -4.50 / Food +4.50;  "Imported refund" Checking +12.25 / Sales -12.25
        "Assets:Current Assets:Checking": Decimal("-4.50") + Decimal("12.25") + Decimal("-27.50") - Decimal("19.99") - Decimal("100.00") - Decimal("14.75") - Decimal("33.00") - Decimal("200.00"),
        FOOD: Decimal("27.50") + Decimal("60.00") + Decimal("4.50"),
        #  t5 Tire shop: Checking -33.00 -> Vehicles:Tires +33.00;  t6 To savings: Checking -200.00 -> Assets:Savings +200.00
        "Vehicles:Tires": Decimal("33.00"),
        "Assets:Savings": Decimal("200.00"),
        "Expenses:Supplies": Decimal("40.00"),
        "Assets:Current Assets:Cash": Decimal("80.00") + Decimal("14.75"),
        "Income:Sales": Decimal("-80.00") - Decimal("12.25"),
        "Imbalance-USD": Decimal("19.99"),
    }.items():
        expected[k] += d

    with piecash.open_book(book, readonly=True, open_if_lock=True) as b:
        for a in b.accounts:
            got = a.get_balance(recurse=False, natural_sign=False)
            check(got == expected[a.fullname], f"balance {a.fullname}: piecash={got} expected={expected[a.fullname]}")
        check(len(b.transactions) == golden["transaction_count"] + 7 - 1, f"transaction count {len(b.transactions)}")
        for t in b.transactions:
            check(sum(s.value for s in t.splits) == 0, f"unbalanced tx {t.description}")
            check(len(t.splits) >= 2, f"short tx {t.description}")
        by = {t.description: t for t in b.transactions}
        check("Mystery deposit" not in by, "deleted transaction still present")
        h = by["Hardware"]
        check(h.post_date.isoformat() == "2026-02-05", f"edited date: {h.post_date}")
        check({s.account.fullname for s in h.splits} == {"Assets:Current Assets:Checking", FOOD}, "edited category")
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
            FOOD: (Decimal("60.00"), "groceries"),
            "Expenses:Supplies": (Decimal("40.00"), ""),
        }, "Big shop lines")
        check(big.post_date.isoformat() == "2026-02-10", "Big shop date")
        check(big.currency.mnemonic == "USD", "Big shop currency")
        costco = by.get("Costco run")
        check(costco is not None, "edited Costco transaction missing")
        if costco is not None:
            check({s.account.fullname: s.value for s in costco.splits} == {
                "Assets:Current Assets:Checking": Decimal("-90.00"), FOOD: Decimal("60.00"),
                "Expenses:Supplies": Decimal("15.25"), "Assets:Current Assets:Cash": Decimal("14.75"),
            }, "edited Costco lines")
            check(all(s.quantity == s.value for s in costco.splits), "Costco value != quantity")
        check("Costco" not in by, "old Costco description still present")

        # reconciliation, as piecash reads it: the credit card is reconciled in full, nothing about its balance changes
        rc_guids = set(meta["reconcile"]["guids"])
        card = [s for t in b.transactions for s in t.splits if s.account.fullname == "Liabilities:Credit Card"]
        check(len(card) == len(rc_guids) == 4, f"credit card splits: {len(card)} vs {len(rc_guids)}")
        check(all(s.reconcile_state == "y" for s in card), f"credit card states: {[s.reconcile_state for s in card]}")
        check(all(s.reconcile_date is not None and s.reconcile_date.date().isoformat() == "2026-01-31" for s in card), f"credit card reconcile dates: {[s.reconcile_date for s in card]}")
        check(meta["reconcile"]["ending"] == "19.00", f"ending balance used: {meta['reconcile']['ending']}")
        check(all(s.reconcile_state != "y" for t in b.transactions for s in t.splits if s.account.fullname != "Liabilities:Credit Card"), "something else was reconciled")

        # CSV import, as piecash reads it
        chk = "Assets:Current Assets:Checking"
        coffee, refund = by.get("Imported coffee"), by.get("Imported refund")
        check(coffee is not None and {s.account.fullname: s.value for s in coffee.splits} == {chk: Decimal("-4.50"), FOOD: Decimal("4.50")}, "Imported coffee lines")
        check(refund is not None and {s.account.fullname: s.value for s in refund.splits} == {chk: Decimal("12.25"), "Income:Sales": Decimal("-12.25")}, "Imported refund lines")
        check(coffee is not None and coffee.post_date.isoformat() == "2026-02-20" and refund.post_date.isoformat() == "2026-02-21", "imported dates")
        imp_ids = set(meta["import"]["ids"])
        seen = set()
        for t in (coffee, refund, by["Pay card"]):
            sp = [s for s in t.splits if s.account.fullname == chk][0]
            try:
                seen.add(sp["online_id"].value)
            except KeyError:
                problems.append(f"{t.description}: no online_id slot on its Checking split")
        check(seen == imp_ids, f"online ids as piecash reads them: {sorted(seen)} vs {sorted(imp_ids)}")
        pay_chk = [s for s in by["Pay card"].splits if s.account.fullname == chk][0]
        check(pay_chk.reconcile_state == "c" and pay_chk.value == Decimal("-42.17"), f"matched Pay card split: {pay_chk.reconcile_state} {pay_chk.value}")

        # accounts, as piecash reads them (it checks the placeholder column against the slot as it loads)
        accs = {a.fullname: a for a in b.accounts}
        check(len(b.accounts) == len(golden["accounts"]) + 5, f"account count {len(b.accounts)}")
        v = accs.get("Vehicles")
        check(v is not None and v.type == "EXPENSE" and bool(v.placeholder) and v.description == "Everything on wheels" and v.parent.type == "ROOT",
              f"Vehicles: {v and (v.type, v.placeholder, v.description)}")
        t = accs.get("Vehicles:Tires")
        check(t is not None and t.type == "EXPENSE" and t.code == "5100" and not t.placeholder and t.parent.fullname == "Vehicles" and t.commodity.mnemonic == "USD",
              f"Tires: {t and (t.type, t.code, t.commodity.mnemonic)}")
        sv = accs.get("Assets:Savings")
        check(sv is not None and sv.type == "BANK" and sv.description == "Emergency fund" and sv.parent.fullname == "Assets" and sv.commodity.mnemonic == "USD",
              f"Savings: {sv and (sv.type, sv.description)}")
        o = accs.get("Expenses:Old stuff")
        check(o is not None and bool(o.hidden) and not o.placeholder, f"Old stuff hidden flag: {o and o.hidden}")
        fin = accs.get("Final name")
        check(fin is not None and fin.type == "INCOME" and fin.code == "9" and fin.description == "renamed" and fin.parent.type == "ROOT",
              f"Final name: {fin and (fin.type, fin.code, fin.description)}")
        check("Temp name" not in accs and "Expenses:Food" not in accs, "old account names still present")
        check(accs[FOOD].description == "Eating out" and accs[FOOD].type == "EXPENSE", "renamed Food account")
        check(all(a.commodity_scu == 100 for a in b.accounts if a.type != "ROOT"), "an account has a non-100 smallest unit")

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
    # online_id: one per imported line, on the split of the account that was imported into, nothing else carries one
    got = {r[0] for r in c.execute("select string_val from slots where name='online_id'")}
    check(got == set(meta["import"]["ids"]), f"online_id slots: {sorted(got)}")
    check(c.execute("select count(*) from slots o left join splits s on s.guid=o.obj_guid where o.name='online_id' and s.guid is null").fetchone()[0] == 0, "online_id slot not on a split")
    check(c.execute("select count(*) from (select obj_guid from slots where name='online_id' group by obj_guid having count(*)>1)").fetchone()[0] == 0, "two online_id slots on one split")
    reconcile_checks()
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
    check(len(new_tx) == 5, f"expected 5 surviving new transactions (3 written by hand, 2 imported), found {len(new_tx)}")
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

    rc = meta["reconcile"]
    reconcile_checks()
    cref = types(p, "splits", "where reconcile_state='c'")
    yrows = types(c, "splits", "where reconcile_state='y'")
    check(yrows, "no reconciled rows in the real-book copy")
    for col, ts in yrows.items():
        check(ts <= cref[col], f"reconciled split .{col}: PHP wrote {sorted(ts)}, GnuCash's cleared rows have {sorted(cref[col])}")
    check(re.fullmatch(r"\d{4}-\d\d-\d\d 10:59:00", rc["date"] + " 10:59:00") is not None, "reconcile_date format")
    # online_id is a string slot on a split, like GnuCash's own string slots (it has written none in this book, so compare with assoc_uri)
    ref = types(p, "slots", "where name='assoc_uri'")
    mine = types(c, "slots", "where name='online_id'")
    for col, ts in mine.items():
        check(ts <= ref[col], f"slots[online_id].{col}: PHP {sorted(ts)} vs GnuCash string slot {sorted(ref[col])}")
    for g, st, rd in c.execute("select s.guid, s.reconcile_state, s.reconcile_date from splits s join slots o on o.obj_guid=s.guid and o.name='online_id'"):
        check(st in ("c", "y", "n"), f"state {st}")
    for sg in meta["import"]["cleared"]:
        check(c.execute("select reconcile_state from splits where guid=?", (sg,)).fetchone()[0] in ("c", "y"), f"matched split {sg} not cleared")   # the bank reconciliation that follows may have reconciled it
        check(p.execute("select reconcile_state from splits where guid=?", (sg,)).fetchone()[0] == "n", f"matched split {sg} was not 'n' before")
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
    # ---- accounts
    old_acc = {r[0] for r in p.execute("select guid from accounts")}
    new_acc = list(meta["accounts"].values())
    now_acc = {g for (g,) in c.execute("select guid from accounts")}
    check(now_acc - old_acc == set(new_acc) and old_acc <= now_acc, f"account set: new={sorted(now_acc - old_acc)}")
    check(p.execute("select * from accounts order by guid").fetchall() == [r for r in c.execute("select * from accounts order by guid") if r[0] in old_acc],
          "pre-existing account rows changed")
    amarks = ",".join("?" * len(new_acc))
    gnucash, php = types(p, "accounts"), types(c, "accounts", f"where guid in ({amarks})", new_acc)
    for col, ts in php.items():
        check(ts <= gnucash[col], f"accounts.{col}: PHP wrote {sorted(ts)}, GnuCash wrote {sorted(gnucash[col])}")
    sibling = p.execute("select commodity_guid, commodity_scu, non_std_scu from accounts where account_type='EXPENSE' and placeholder=0 limit 1").fetchone()
    for g, name, typ, parent, hidden, ph in c.execute(f"select guid,name,account_type,parent_guid,hidden,placeholder from accounts where guid in ({amarks})", new_acc):
        check((c.execute("select commodity_guid, commodity_scu, non_std_scu from accounts where guid=?", (g,)).fetchone()) == sibling, f"{name}: currency/scu differ from GnuCash accounts")
        check(c.execute("select code, description from accounts where guid=?", (g,)).fetchone() is not None, f"{name}: missing")
    grp, child, hid = (meta["accounts"][k] for k in ("group", "child", "hidden"))
    root = c.execute("select root_account_guid from books").fetchone()[0]
    check(c.execute("select parent_guid, placeholder, hidden, account_type from accounts where guid=?", (grp,)).fetchone() == (root, 1, 0, "EXPENSE"), "group row")
    check(c.execute("select parent_guid, name, code, description, placeholder, hidden from accounts where guid=?", (child,)).fetchone() == (grp, "Verify child 2", "42", "edited", 0, 0), "edited child row")
    check(c.execute("select parent_guid, placeholder, hidden, account_type from accounts where guid=?", (hid,)).fetchone() == (root, 0, 1, "BANK"), "hidden row")
    # flag slots: identical in layout to the placeholder slots GnuCash wrote, and in step with the columns, book-wide
    cols = "slot_type,int64_val,string_val,double_val,timespec_val,guid_val,numeric_val_num,numeric_val_denom,gdate_val"
    real_slot = p.execute(f"select {cols} from slots where name='placeholder' limit 1").fetchone()
    check(real_slot is not None, "no GnuCash placeholder slot to compare with")
    check(c.execute(f"select {cols} from slots where name='placeholder' and obj_guid=?", (grp,)).fetchall() == [real_slot], "placeholder slot layout differs from GnuCash's")
    check(c.execute(f"select {cols} from slots where name='hidden' and obj_guid=?", (hid,)).fetchall() == [real_slot], "hidden slot layout differs from the placeholder layout GnuCash wrote")
    check(c.execute("select count(*) from slots where obj_guid in (?,?) and name in ('placeholder','hidden')", (child, root)).fetchone()[0] == 0, "stray flag slots")
    check(c.execute("select count(*) from accounts a where a.placeholder != (select count(*)>0 from slots s where s.obj_guid=a.guid and s.name='placeholder')").fetchone()[0] == 0, "placeholder column and slot disagree")
    check(c.execute("select count(*) from accounts a where a.hidden != (select count(*)>0 from slots s where s.obj_guid=a.guid and s.name='hidden')").fetchone()[0] == 0, "hidden column and slot disagree")
    check(c.execute("select count(*) from (select parent_guid, lower(name) from accounts group by 1,2 having count(*)>1)").fetchone()[0] == 0, "duplicate sibling names")
    # the pre-existing data is untouched
    check({g for (g,) in c.execute("select guid from splits") if g in old_split} == old_split, "pre-existing split rows changed/removed")
    check(c.execute("select count(*) from gnclock").fetchone()[0] == p.execute("select count(*) from gnclock").fetchone()[0], "gnclock rows differ from pristine")
    check(c.execute("pragma integrity_check").fetchone()[0] == "ok", "sqlite integrity_check")

print("PROBLEMS:" if problems else "ALL CHECKS PASSED", *problems, sep="\n  ")
sys.exit(1 if problems else 0)
