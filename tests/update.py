"""An update over data: `update.py before` with the older build installed, then the new one, then `update.py after`."""
import pathlib

step = __import__("sys").argv.pop(1)
from stage import *

KEPT = pathlib.Path(__file__).with_name(".update.json")
TABLES = ("places", "parts", "cares", "backups", "space")


def rows():
    return {table: do("sql", f"select * from bakplus_{table}") for table in TABLES}


def quiet(uuid):
    end_ = time.time() + 120
    while time.time() < end_ and do("sql", "select count(*) n from bakplus_runs where uuid = ? and status in ('waiting', 'running')", [uuid])[0]["n"]:
        time.sleep(1)


def before():
    place("main", second_id=place("second")[0])
    do("sql", "update bakplus_places set sort = if(name like 'Loss main%', -2, sort)")
    A = new("update")
    sh(NODE, f"cd '{folder(A)}'; mkdir -p world; head -c 200000 /dev/urandom > world/a.dat; echo one > server.properties")
    _, first = backup(A)
    sh(NODE, f"echo two > '{folder(A)}/server.properties'")
    backup(A)
    ask("admin", "PATCH", url(A, f"/{first['id']}"), {"locked": True, "note": "before the update"})
    quiet(A)
    status, got = ask("admin", "PUT", url(A, "/plan"), {"plan": {"kind": "daily", "at": "03:10", "zone": "Europe/Vienna"}, "keep": {"days": 3, "weeks": 2, "months": 1, "hand": True}, "ignored": "logs/", "databases": True})
    is_("plan and rules are saved", 200, status)
    KEPT.write_text(json.dumps({"server": A, "servers": servers, "places": places, "rows": rows(), "page": page(A), "sums": sh(NODE, f"cd '{folder(A)}'; sha256sum world/a.dat").split()[0]}))


def after():
    kept = json.loads(KEPT.read_text())
    A = kept["server"]
    servers.extend(kept["servers"])
    places.extend(kept["places"])
    try:
        now = rows()
        for table in TABLES:
            # A newer version may have more columns; what was there has to be the same.
            lost = [row for row in kept["rows"][table] if not any(all(one.get(key) == value for key, value in row.items() if key not in ("updated_at", "looked_at", "sort")) for one in now[table])]
            is_(f"rows of {table}", [], lost)
        status, got = ask("admin", "GET", url(A))
        is_("the page", 200, status)
        old = kept["page"]
        is_("its backups", [(one["id"], one["locked"], one["note"]) for one in old["backups"]], [(one["id"], one["locked"], one["note"]) for one in got["backups"]])
        is_("its rules and plan", [old["care"].get(key) for key in ("plan", "keep", "ignored", "next_at")], [got["care"].get(key) for key in ("plan", "keep", "ignored", "next_at")])
        for path in ("", "/servers"):
            is_(f"admin page {path or '/'}", 200, ask("admin", "GET", ADMIN + path)[0])
        sh(NODE, f"rm '{folder(A)}/world/a.dat'")
        first = min(one["id"] for one in got["backups"])
        do("sql", "update bakplus_places set sort = -5 where id = ?", [min(kept["places"], key=lambda one: one != kept["rows"]["parts"][0]["place_id"])])
        is_("bringing back from before the update", "done", back(A, first, paths=["world/a.dat"], how="over")["status"])
        is_("the file is the same", kept["sums"], sh(NODE, f"cd '{folder(A)}'; sha256sum world/a.dat").split()[0])
        is_("a new backup", "done", backup(A)[0]["status"])
    finally:
        KEPT.unlink()


if step == "before":
    before()
    print("ready", len(servers), "server", len(places), "storages")
else:
    play([("after the update", after)])
