"""What must never happen: something lost, or something said that is not so. Each part was seen to go wrong once. python tests/losses.py [number …]"""
from stage import *

KEEP = {"days": 1, "weeks": 0, "months": 0, "hand": False}
PLAN = {"kind": "off", "zone": "UTC"}


def rules():
    A = new("rules")
    ids = []
    for ago in (5, 4, 3, 0):
        do("put", A, "/a.txt", f"day {ago}")
        run, row = backup(A)
        do("sql", "update bakplus_backups set made_at = date_sub(utc_timestamp(), interval ? day) where id = ?", [ago, row["id"]])
        ids.append(row["id"])
    do("people", [WHO])
    rights = ["ext.backups-plus.view", "ext.backups-plus.plan", "ext.backups-plus.make"]
    do("rights", A, WHO, rights)
    count = lambda: page(A)["count"]
    wish = {"plan": PLAN, "keep": KEEP, "ignored": None, "databases": True}
    status, got = ask(WHO, "PUT", url(A, "/plan"), wish)
    is_("harder rules without the right to delete", 403, status)
    tick(), time.sleep(4)
    is_("nothing was deleted by it", 4, count())
    is_("easier rules without it", 200, ask(WHO, "PUT", url(A, "/plan"), {**wish, "keep": {"days": 30, "weeks": 9, "months": 9, "hand": True}})[0])
    is_("fewer kept, though nothing goes today", 403, ask(WHO, "PUT", url(A, "/plan"), {**wish, "keep": {"days": 20, "weeks": 9, "months": 9, "hand": True}})[0])
    do("rights", A, WHO, [*rights, "ext.backups-plus.delete"])
    status, got = ask(WHO, "PUT", url(A, "/plan"), wish)
    is_("with the right it is asked first", (409, sorted(ids[:3])), (status, sorted(one["id"] for one in got.get("goes", []))))
    is_("another list than the one shown", 409, ask(WHO, "PUT", url(A, "/plan"), {**wish, "goes": ids[:2]})[0])
    is_("the list was seen", 200, ask(WHO, "PUT", url(A, "/plan"), {**wish, "goes": ids[:3]})[0])
    tick(), time.sleep(4)
    is_("not at once", 4, count())
    is_("said when", True, page(A)["care"].get("rules_from") is not None)
    backup(A)
    is_("not after the next backup either", 5, count())
    last = max(one['id'] for one in page(A)['backups'])
    do("sql", "update bakplus_cares set rules_from = date_sub(utc_timestamp(), interval 1 hour) where uuid = ?", [A])
    do("php", "return \\Illuminate\\Support\\Facades\\Artisan::call('backups-plus:tick');")
    is_("in the morning", True, until(count, 2, 60))
    is_("exactly those that were shown", sorted([ids[3], last]), sorted(one['id'] for one in page(A)['backups']))
    for bad in (-3, 'six', '', None, 1.5):
        status, got = ask("admin", "PUT", url(A, "/plan"), {**wish, "keep": {**KEEP, "months": bad}})
        is_(f"months {bad!r}", (422, True), (status, 'keep.months' in json.dumps(got)))


def imports():
    A = new("imports")
    do("put", A, "/world.txt", "a world")
    name = database(A, "shop")
    sql(f"create table {name}.items (id int primary key); insert into {name}.items values (1)")
    _, row = backup(A)
    is_("the first backup is complete", False, row.get("incomplete", False))
    sql(f"insert into {name}.items values (2); create view {name}.broken as select id from {name}.items; create table {name}.gone (id int); create or replace view {name}.broken as select id from {name}.gone; drop table {name}.gone")
    run = back(A, row["id"], databases=[name])
    is_("not brought back", ("failed", "safety_databases"), (run["status"], run["code"]))
    is_("the live database is untouched", "1 2", sql(f"select id from {name}.items").replace("\n", " "))
    do("put", A, "/a.txt", "x")
    sql(f"drop view {name}.broken")
    run = back(A, row["id"], databases=[name])
    is_("brought back when the safety backup holds it", ("done", "1"), (run["status"], sql(f"select id from {name}.items")))


def incomplete():
    A = new("incomplete")
    do("put", A, "/a.txt", "one"), do("put", A, "/left.log", "left out")
    do("put", A, "/.pteroignore", "*.log\n")
    _, good = backup(A)
    was = page(A)["care"]["good_at"]
    is_("left out on purpose is complete", False, good.get("incomplete", False))
    root(f"cd {DATA}/{A}; echo secret > shut.txt; chown 0:0 shut.txt; chmod 600 shut.txt")
    time.sleep(1.1)
    run, bad = backup(A)
    is_("said to be incomplete", True, bad.get("incomplete"))
    is_("what is missing", ["shut.txt"], (bad.get("lacks") or {}).get("files"))
    care = page(A)["care"]
    is_("not the last good one", was, care["good_at"])
    is_("counted as a failure", 1, care["failures"])
    backup(A)
    is_("a mail after the second", True, until(lambda: do("sql", "select mailed_at from bakplus_cares where uuid = ?", [A])[0]["mailed_at"] is not None, True, 20))
    do("sql", "update bakplus_cares set `keep` = ?, rules_from = null where uuid = ?", [json.dumps(KEEP), A])
    tick(), time.sleep(6)
    is_("the rules keep the complete one", True, good["id"] in [one["id"] for one in page(A)["backups"]])
    root(f"rm {DATA}/{A}/shut.txt")
    backup(A)
    is_("good again", 0, page(A)["care"]["failures"])


def exact():
    A = new("exact")
    do("put", A, "/a.txt", "one")
    _, row = backup(A)
    do("put", A, "/a.txt", "two"), do("put", A, "/.pteroignore", "*.log\n"), do("put", A, "/chat.log", "never saved")
    root(f"cd {DATA}/{A}; echo secret > shut.txt; chown 0:0 shut.txt; chmod 600 shut.txt")
    run = back(A, row["id"], how="exact")
    is_("stopped before anything is lost", ("failed", "not_held"), (run["status"], run["code"]))
    is_("named", ["chat.log", "shut.txt"], sorted((run["data"].get("not_held") or {}).get("files", [])))
    is_("all is there", "two", sh(NODE, f"cd '{folder(A)}'; ls chat.log shut.txt >/dev/null && cat a.txt"))
    if run["status"] != "failed":
        return
    shown = next(one for one in page(A)["runs"] if one["id"] == run["id"])
    is_("the page names them", 2, len(shown["not_held"]["files"]))
    do("put", A, "/more.log", "came later")
    status, got = ask("admin", "POST", url(A, f"/runs/{run['id']}/anyway"))
    is_("the person decides", 202, status)
    again = wait(got["run"]["id"])
    is_("another file than those shown", ("failed", "not_held", 3), (again["status"], again["code"], again["data"]["not_held"]["count"]))
    run = wait(ask("admin", "POST", url(A, f"/runs/{again['id']}/anyway"))[1]["run"]["id"])
    is_("then it is done", ("done", None), (run["status"], run["code"]))
    is_("exactly", "one gone", sh(NODE, f"cd '{folder(A)}'; cat a.txt; [ -e shut.txt ] || echo ' gone'").strip())


def dots():
    A = new("dots")
    name = database(A, "dots")
    sql(f"create table {name}.t (id int); insert into {name}.t values (7)")
    do("sql", "update bakplus_cares set ignored = ? where uuid = ?", [".*\n*.sql*", A])
    do("put", A, "/.hidden", "x")
    _, row = backup(A)
    is_("the database is in it", [name], row["databases"])
    sql(f"delete from {name}.t")
    run = back(A, row["id"], how="newer", databases=[name])
    is_("only where older, and the database all the same", ("done", [], "7"), (run["status"], run["data"].get("remarks", []), sql(f"select id from {name}.t")))
    is_("nothing of ours is left", "", sh(NODE, f"ls -d '{folder(A)}/.backups-plus' 2>/dev/null || true").strip())
    # Whoever may read files has not therefore the right to see the databases.
    seen = subprocess.Popen(["docker", "exec", "-i", NODE, "sh"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, env=env)
    seen.stdin.write(f"i=0; while [ $i -lt 1500 ]; do cat '{folder(A)}'/.backups-plus/databases/* 2>/dev/null; sleep 0.02; i=$((i+1)); done".encode())
    seen.stdin.close()
    backup(A)
    text = seen.stdout.read()
    is_("a written out database was there and cannot be read", (True, False), (len(text) > 0, b"INSERT INTO" in text or b"CREATE TABLE" in text))


def storages():
    second, _ = place("second")
    one, key = place("first", second_id=second)
    A = new("storages")
    do("put", A, "/a.txt", "kept")
    _, row = backup(A)
    is_("a second copy", True, row["second"]["there"])
    is_("locked", 200, ask("admin", "PATCH", url(A, f"/{row['id']}"), {"locked": True})[0])
    until(lambda: do("sql", "select count(*) n from bakplus_runs where uuid = ? and status in ('waiting','running')", [A])[0]["n"], 0, 60)
    is_("the first storage goes", 204, ask("admin", "DELETE", f"{ADMIN}/places/{one}")[0])
    left = page(A)["backups"]
    is_("its copy is the first one now", [(f"Loss second {N}", True)], [(row["place"], row["locked"]) for row in left])
    do("put", A, "/a.txt", "wrong")
    if left:
        run = back(A, left[0]["id"], safety=False)
        is_("and good", ("done", "kept"), (run["status"], sh(NODE, f"cat '{folder(A)}/a.txt'")))
    # The other one as well, and back again with the key.
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Loss again {N}", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": key, "config": {"folder": f"loss-first-{N}"}})
    is_("added again", 201, status)
    places.append(got.get("id"))
    do("sql", "update bakplus_places set sort = if(id = ?, -2, 5)", [got["id"]])
    until(lambda: len(page(A)["backups"]), 2, 100)
    found = [one for one in page(A)["backups"] if one["place"] == f"Loss again {N}"]
    is_("found again and locked", [True], [one["locked"] for one in found])
    do("sql", "update bakplus_cares set `keep` = ?, rules_from = null where uuid = ?", [json.dumps(KEEP), A])
    do("sql", "update bakplus_backups set made_at = date_sub(utc_timestamp(), interval 90 day) where uuid = ?", [A])
    backup(A)
    tick(), time.sleep(6)
    is_("the rules leave it alone", 3, page(A)["count"])


def names():
    A = new("names")
    sh(NODE, f"cd '{folder(A)}'; printf old > \"$(printf 'a\\tb')\"; printf old > axb; printf old > \"$(printf 'c\\nd')\"; printf old > cxd")
    _, row = backup(A)
    sh(NODE, f"cd '{folder(A)}'; for f in \"$(printf 'a\\tb')\" axb \"$(printf 'c\\nd')\" cxd; do printf new > \"$f\"; done")
    run = back(A, row["id"], paths=["a\tb", "c\nd"], stop=False)
    got = sh(NODE, f"cd '{folder(A)}'; cat \"$(printf 'a\\tb')\" axb \"$(printf 'c\\nd')\" cxd")
    is_("exactly these names", "oldnewoldnew" if run["status"] == "done" else "newnewnewnew", got)
    print("  ", run["status"], run["code"])
    do("sql", "update bakplus_cares set ignored = ? where uuid = ?", ["a\tb", A])
    _, row = backup(A)
    is_("left out by its exact name", ["axb"], [one["name"] for one in ask("admin", "GET", url(A, f"/{row['id']}/files"), {"folder": ""})[1]["items"] if one["name"].startswith("a")])


def slow():
    A = new("slow")
    name = database(A, "slow")
    sql(f"create table {name}.t (id int); insert into {name}.t values (7)")
    holder = sql(f"lock tables {name}.t write; select sleep(75)", False)
    time.sleep(1)
    B = new("other")
    began = time.time()
    run, row = backup(A)
    holder.wait()
    print("   took", round(time.time() - began), "seconds")
    is_("a database that takes longer than a step of the queue", ("done", [name]), (run["status"], (row or {}).get("databases")))


play([("rules", rules), ("imports", imports), ("incomplete", incomplete), ("exact", exact), ("dots and older", dots), ("storages and locks", storages), ("names", names), ("slow databases", slow)])
