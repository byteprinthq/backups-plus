"""The whole circle with a real node, proven by checksums. python tests/circle.py  (on the computer that runs the test panel)"""
import json, random, time
from kit import *

ADMIN = "/api/admin/extensions/backups-plus"
A = B = place = second = None
QUIET = "-not -path './heard.txt' -not -path './.backups-plus*'"


def url(uuid, rest=""):
    return f"/api/client/servers/{uuid}/extensions/backups-plus{rest}"


def backup(uuid, note=None):
    status, got = ask("admin", "POST", url(uuid), {"note": note})
    is_("backup is taken", 202, status)
    run = wait(got["run"]["id"])
    is_(f"backup {note}", ("done", None), (run["status"], run["code"]))
    return run["data"].get("saved")


def back(uuid, saved, **wish):
    body = {"paths": [], "how": "over", "stop": True, "start": False, "safety": False, "databases": [], "second": False, "server": None, **wish}
    status, got = ask("admin", "POST", url(uuid, f"/{saved}/restore"), body)
    if not is_("restore is taken", 202, status):
        print(got)
        return None
    run = wait(got["run"]["id"])
    is_(f"restore {wish}", ("done", None), (run["status"], run["code"]))
    return run


try:
    # Leftovers of a run that was stopped half way.
    for row in do("sql", "select uuid from servers where name like 'Circle %'"):
        do("delete", row["uuid"])
    for row in do("sql", "select id from bakplus_places where name like 'Circle%'"):
        ask("admin", "DELETE", f"{ADMIN}/places/{row['id']}")
    stamp = f"circle-{int(time.time())}"
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": "Circle", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"folder": stamp}})
    if not is_("place", 201, status):
        raise RuntimeError(got)
    place, key = got["id"], got["sheet"]["key"]
    do("sql", "update bakplus_places set sort = 0 where id = ?", [place])
    is_("the key is shown", True, isinstance(key, str) and len(key) >= 32)
    is_("the key is shown once", False, key in json.dumps(ask("admin", "GET", ADMIN)[1]))
    do("sql", "update bakplus_places set sort = -1 where id = ?", [place])

    A = server("Circle A", "admin")
    B = server("Circle B", "admin")
    ready(A), ready(B)
    game = open(f"{HERE}/game.py", encoding="utf8").read()
    do("put", A, "/game.py", game)
    # Many files, some of them awkward.
    sh(WINGS, f"""set -e; cd '{folder(A)}'
i=0; while [ $i -lt 60 ]; do mkdir -p "plugins/p$i/data"; j=0; while [ $j -lt 50 ]; do echo "file $i $j $RANDOM" > "plugins/p$i/data/$j.yml"; j=$((j+1)); done; i=$((i+1)); done
mkdir -p 'with space/عربي' empty deep/a/b/c/d/e; echo one > 'with space/عربي/ملف.txt'; printf 'x' > "it's \\"odd\\" [x]*.txt"; echo hidden > .secret; : > zero
dd if=/dev/urandom of=big.bin bs=1M count=40 2>/dev/null; ln -s big.bin link; ln -s /etc/passwd outside; chmod 755 plugins/p1/data/1.yml; touch -d '2020-02-02 02:02:02' plugins/p2/data/2.yml
chown -Rh "$(stat -c %u:%g game.py)" .""")
    one = sums(A)
    first = backup(A, "first")
    is_("the backup changed nothing", one, sums(A))
    sh(WINGS, f"""set -e; cd '{folder(A)}'; echo changed > plugins/p3/data/3.yml; rm -r plugins/p4; echo new > plugins/new.yml; dd if=/dev/urandom of=big.bin bs=1M count=2 seek=10 conv=notrunc 2>/dev/null; chown -Rh "$(stat -c %u:%g game.py)" .""")
    two = sums(A)
    middle = backup(A, "second")
    sh(WINGS, f"cd '{folder(A)}'; rm -r plugins; echo junk > junk.txt; echo broken > big.bin")
    third = backup(A, "third")

    _, page = ask("admin", "GET", url(A))
    rows = {row["id"]: row for row in page["backups"]}
    is_("three backups", [third, middle, first], [row["id"] for row in page["backups"]])
    # Files are cut into pieces of 0.5 to 8 MB: the 2 MB that changed touch two or three of them.
    is_("only what changed is stored", True, rows[middle]["added"] < 24_000_000 < 40_000_000 < rows[first]["size"])
    print("  first", rows[first]["files"], "files", rows[first]["size"], "bytes, second added", rows[middle]["added"])
    status, changes = ask("admin", "GET", url(A, f"/{middle}/compare"), {"with": first})
    found = {path.strip("/"): kind for path, kind in changes["changes"]}
    is_("compare", ("changed", "added", "removed", "changed"), (found.get("plugins/p3/data/3.yml"), found.get("plugins/new.yml"), found.get("plugins/p4/data/0.yml"), found.get("big.bin")))
    is_("compare names nothing else", [], [path for path in found if not path.startswith(("plugins", "big.bin"))])
    _, got = ask("admin", "GET", url(A, f"/{first}/files"), {"folder": "with space/عربي"})
    is_("look inside", ["ملف.txt"], [item["name"] for item in got["items"]])

    # Everything, exactly.
    back(A, first, how="exact")
    is_("exactly the first", one, sums(A))
    back(A, middle, how="exact")
    is_("exactly the second", two, sums(A))
    # Over: later files stay.
    sh(WINGS, f"cd '{folder(A)}'; echo later > later.txt; echo wrong > plugins/p3/data/3.yml; rm big.bin; chown $(stat -c %u:%g game.py) later.txt")
    back(A, middle, how="over")
    after = sums(A)
    is_("over brings all back", [], [row for row in two if row not in after])
    is_("over keeps the later file", True, any(row.endswith("./later.txt") for row in after))
    # Newer files are kept, missing ones come back.
    sh(WINGS, f"cd '{folder(A)}'; echo newer > plugins/p3/data/3.yml; echo older > plugins/p5/data/5.yml; touch -d '2019-01-01' plugins/p5/data/5.yml; rm plugins/p6/data/6.yml")
    back(A, middle, how="newer")
    is_("newer", "newer", sh(WINGS, f"cat '{folder(A)}/plugins/p3/data/3.yml'").strip())
    is_("older was replaced", [row for row in two if "p5/data/5.yml" in row or "p6/data/6.yml" in row], [row for row in sums(A) if "p5/data/5.yml" in row or "p6/data/6.yml" in row])
    # Some, over and beside.
    sh(WINGS, f"cd '{folder(A)}'; echo a > plugins/p7/data/7.yml; echo b > plugins/p8/data/8.yml; echo c > zero")
    back(A, first, paths=["plugins/p7", "zero"], how="over", stop=False)
    is_("only the chosen", ["b"], sh(WINGS, f"cd '{folder(A)}'; cat zero plugins/p8/data/8.yml").split())
    is_("the chosen folder", [row for row in one if "/p7/" in row], [row for row in sums(A) if "/p7/" in row])
    before = sums(A)
    run = back(A, first, paths=["with space", "it's \"odd\" [x]*.txt"], how="beside")
    to = run["data"]["to"]
    is_("beside changes nothing", before, [row for row in sums(A) if to not in row])
    is_("beside", [row for row in one if "odd" in row or "with space" in row], sums(A, to))
    # On a new server.
    status, got = ask("admin", "POST", url(A, f"/{first}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": False, "databases": [], "second": False, "server": B})
    is_("to a new server", 202, status)
    is_("on a new server ends", "done", wait(got["run"]["id"])["status"])
    is_("the same on a new server", one, sums(B))
    # With a safety backup, and back again with it.
    sh(WINGS, f"cd '{folder(A)}'; rm -r restored-*")
    now = sums(A)
    # What Scanner puts there for a moment: nobody's file, so it is in no backup and never keeps one from being brought back.
    passing = ".scanner-check-96-0123456789abcdef"
    sh(WINGS, f"cd '{folder(A)}'; echo x > {passing}; chown $(stat -c %u:%g game.py) {passing}")
    run = back(A, first, how="exact", safety=True)
    is_("first again", one, sums(A))
    safety = ask("admin", "GET", url(A))[1]["backups"][0]
    is_("safety backup", "safety", safety["kind"])
    is_("not in it what Scanner had there", False, passing in json.dumps(ask("admin", "GET", url(A, f"/{safety['id']}/files"), {"folder": ""})[1]))
    back(A, safety["id"], how="exact")
    is_("undone", now, sums(A))

    # A download is the same bytes.
    status, got = ask("admin", "POST", url(A, f"/{first}/pack"), {"path": "big.bin", "folder": False})
    run = wait(got["run"]["id"])
    is_("packed", ("done", None), (run["status"], run["code"]))
    is_("the link", True, "/download/file?token=" in ask("admin", "GET", url(A, f"/runs/{run['id']}/link"))[1].get("url", ""))
    is_("the same bytes", [row for row in one if row.endswith(" ./big.bin")][0].split()[0], sh(WINGS, f"sha256sum '{folder(A)}/{run['data']['file']}'").split()[0])
    status, got = ask("admin", "POST", url(A, f"/{first}/pack"), {"path": "", "folder": True})
    run = wait(got["run"]["id"])
    is_("packed whole", ("done", None), (run["status"], run["code"]))

    # A game that runs: told to save, quiet while its files are read, and surely let go.
    do("power", A, "start")
    is_("game runs", True, until(lambda: do("state", A), "running"))
    time.sleep(2)
    live = backup(A, "while it runs")
    heard = [row.split(" ", 1)[1] for row in sh(WINGS, f"cat '{folder(A)}/heard.txt'").splitlines()]
    is_("commands", ["save-off", "save-all flush", "save-on"], heard)
    status, got = ask("admin", "POST", url(A, f"/{live}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": False, "databases": [], "second": False, "server": B})
    wait(got["run"]["id"])
    halves = sh(WINGS, f"cd '{folder(B)}/world'; cat left.json; echo; cat right.json").split("\n")
    is_("the two halves fit together", halves[0], halves[1])
    is_("the game still runs", "running", do("state", A))
    moving = lambda: sh(WINGS, f"cat '{folder(A)}/world/left.json'")
    was = moving()
    is_("and writes again", True, until(lambda: moving() != was, True, 5))
    # The storage goes away in the middle: save-on all the same.
    sh(NODE, f"mv /var/lib/byteprint-node/backups/{stamp}-node-1 /var/lib/byteprint-node/backups/{stamp}-gone")
    status, got = ask("admin", "POST", url(A), {"note": "storage gone"})
    run = wait(got["run"]["id"], 400)
    print("  storage gone:", run["code"], run["detail"])
    is_("an empty storage is not a good one", ("failed", "store_empty"), (run["status"], run["code"]))
    sh(NODE, f"rm -rf /var/lib/byteprint-node/backups/{stamp}-node-1; mv /var/lib/byteprint-node/backups/{stamp}-gone /var/lib/byteprint-node/backups/{stamp}-node-1")
    is_("let go after a failure", "save-on", sh(WINGS, f"tail -n1 '{folder(A)}/heard.txt'").split(" ", 1)[1].strip())
    is_("the page says why", True, bool(ask("admin", "GET", url(A))[1]["care"]["failed"]))
    # Restore of everything while it runs: stopped, written, started again.
    run = back(A, first, how="exact", start=True)
    is_("started again", True, until(lambda: do("state", A), "running"))
    do("power", A, "kill")
    until(lambda: do("state", A), "offline")

    # Plain restic with the key alone, as the README says: no panel, no program.
    plain = f"""export RESTIC_REPOSITORY=/var/lib/byteprint-node/backups/{stamp}-node-1 RESTIC_PASSWORD='{key_of(key)}' RESTIC_CACHE_DIR=/tmp/plain-cache; R=/usr/local/lib/byteprint-node/restic"""
    listed = json.loads(sh(NODE, f"{plain}; $R snapshots --no-lock --json --host {A}"))
    print("  plain restic lists:", len(listed), listed[0]["paths"], listed[0].get("tags"))
    oldest = min(listed, key=lambda one: one["time"])
    sh(NODE, f"{plain}; $R restore --no-lock {oldest['id'][:8]} --target /tmp/plain")
    is_("plain restic, the same bytes", one, sums(None, at="/tmp/plain"))
    sh(NODE, "rm -rf /tmp/plain /tmp/plain-cache")

    # The panel forgets the storage and finds everything again with the key.
    count = do("sql", "select count(*) n from bakplus_backups where uuid = ? and place_id = ?", [A, place])[0]["n"]
    is_("removed", 204, ask("admin", "DELETE", f"{ADMIN}/places/{place}")[0])
    do("sql", "delete from bakplus_cares where uuid = ?", [A])
    is_("nothing listed", 0, ask("admin", "GET", url(A))[1]["count"])
    body = {"name": "Circle", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "config": {"folder": stamp}}
    status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "encryption": "not the key at all, but long enough"})
    is_("a wrong key is refused", (422, "wrong_key"), (status, got.get("code")))
    status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "encryption": key})
    is_("the right key", (201, None), (status, got.get("sheet")))
    place = got["id"]
    do("sql", "update bakplus_places set sort = 0 where id = ?", [place])
    # Nobody has to do anything for a server that still exists: the clock brings its backups back.
    is_("back in the list by themselves", True, until(lambda: len(ask("admin", "GET", url(A))[1]["backups"]), count, 150))
    is_("and the last good one is known", True, ask("admin", "GET", url(A))[1]["care"]["good_at"] is not None)
    _, got = ask("admin", "POST", f"{ADMIN}/places/{place}/found")
    mine = [row for row in got["found"] if row["host"] == A]
    is_("found again", [(count, "Circle A")], [(row["count"], row["server"]) for row in mine])
    is_("belongs to it again", (200, count), (lambda s: (s[0], s[1].get("count")))(ask("admin", "POST", f"{ADMIN}/places/{place}/hand", {"host": A, "part": mine[0]["part"], "server": A})))
    again = [row for row in ask("admin", "GET", url(A))[1]["backups"] if row["note"] == "first"][0]
    back(A, again["id"], how="exact")
    is_("and still exactly the first", one, sums(A))

    # Checked, with a trial.
    is_("check", 202, ask("admin", "POST", f"{ADMIN}/places/{place}/check")[0])
    is_("checked", True, until(lambda: do("sql", "select count(*) n from bakplus_runs where kind = 'check' and status in ('waiting','running')")[0]["n"], 0, 200))
    row = do("sql", "select checked_at, check_code, tried_at, try_code from bakplus_parts where place_id = ?", [place])[0]
    is_("readable and tried", (True, None, True, None), (row["checked_at"] is not None, row["check_code"], row["tried_at"] is not None, row["try_code"]))

    # Deleting frees space and leaves the others whole.
    is_("lock", 200, ask("admin", "PATCH", url(A, f"/{again['id']}"), {"locked": True})[0])
    is_("locked stays", 422, ask("admin", "POST", url(A, "/delete"), {"ids": [again["id"]]})[0])
    others = [row["id"] for row in ask("admin", "GET", url(A))[1]["backups"] if row["id"] != again["id"]]
    is_("delete", 202, ask("admin", "POST", url(A, "/delete"), {"ids": others})[0])
    is_("deleted", True, until(lambda: do("sql", "select count(*) n from bakplus_backups where uuid = ?", [A])[0]["n"], 1, 200))
    sh(WINGS, f"cd '{folder(A)}'; rm -rf plugins")
    back(A, again["id"], how="exact")
    is_("the one that is left is whole", one, sums(A))

    # The server is deleted; its backups wait and go to another one.
    do("delete", A)
    gone, A = A, None
    _, got = ask("admin", "GET", f"{ADMIN}/servers", {"show": "gone"})
    is_("listed as deleted", ["Circle A"], [row["name"] for row in got["servers"] if row["uuid"] == gone])
    is_("handed to another", (200, 1), (lambda s: (s[0], s[1].get("count")))(ask("admin", "POST", f"{ADMIN}/places/{place}/hand", {"host": gone, "part": do("sql", "select part_id from bakplus_backups where uuid = ? limit 1", [gone])[0]["part_id"], "server": B})))
    row = [row for row in ask("admin", "GET", url(B))[1]["backups"] if row["note"] == "first"][0]
    sh(WINGS, f"cd '{folder(B)}'; rm -rf plugins big.bin")
    back(B, row["id"], how="exact")
    is_("back from a deleted server", one, sums(B))
finally:
    for one in (A, B):
        if one:
            do("delete", one)
    if place and "--keep" not in sys.argv:
        do("sql", "delete from bakplus_runs where uuid in (?, ?)", [A or "", B or ""])
        do("sql", "delete from bakplus_backups where place_id = ?", [place])
        ask("admin", "DELETE", f"{ADMIN}/places/{place}")
        do("sql", "delete from bakplus_cares where name like 'Circle %'")
        sh(NODE, "rm -rf /var/lib/byteprint-node/backups/circle-*")
end()
