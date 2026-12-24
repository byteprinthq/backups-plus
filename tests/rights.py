"""Every route as nobody, a stranger, people with and without each right, and with wrong input. The backups are only rows: nothing here
reaches a storage. python tests/rights.py  (on the computer that runs the test panel)"""
import json
from kit import *

ADMIN = "/api/admin/extensions/backups-plus"
R = "ext.backups-plus."
FILES = ["file.read", "file.read-content", "file.create", "file.update"]
people = {
    "bak-viewer": [R + "view"],
    "bak-plain": ["file.read", "file.delete", "control.stop"],
    "bak-maker": [R + "view", R + "make"],
    "bak-restorer": [R + "view", R + "restore", *FILES],
    "bak-deleter": [R + "view", R + "delete"],
    "bak-loader": [R + "view", R + "download", *FILES],
    "bak-planner": [R + "view", R + "plan"],
}
A = B = place = part = None


def url(uuid, rest=""):
    return f"/api/client/servers/{uuid}/extensions/backups-plus{rest}"


def row(uuid, note):
    do("sql", "insert into bakplus_backups (uuid, host, place_id, part_id, snapshot, kind, note, made_at, `databases`) values (?, ?, ?, ?, ?, 'hand', ?, now(), ?)", [uuid, uuid, place, part, (note + "0" * 64)[:64], note, json.dumps([{"name": "s1_shop", "file": "s1_shop.sql", "sum": "x"}])])
    return do("sql", "select max(id) id from bakplus_backups")[0]["id"]


def busy():
    # A lock is also written down at the storage; that is no work on a server.
    return do("sql", "select count(*) n from bakplus_runs where kind <> 'mark' and uuid in (?, ?)", [A, B])[0]["n"]



def ready_again():
    """What the maker began here for real has to end first."""
    for _ in range(240):
        if not do("sql", "select count(*) n from bakplus_runs where uuid in (?, ?) and status in ('waiting', 'running')", [A, B])[0]["n"]:
            return
        time.sleep(1)
    raise RuntimeError("work does not end")


# Storages of others on this panel, or of the owner: a backup really begins then.
stores = do("sql", "select count(*) n from bakplus_places where active = 1 and name <> 'Rights'")[0]["n"]
try:
    do("away", "bak-%")
    for one in do("sql", "select uuid from servers where name like 'Rights %'"):
        do("delete", one["uuid"])
    do("sql", "delete from bakplus_places where name = 'Rights'")
    do("sql", "delete from bakplus_cares where name like 'Rights %'")
    do("people", [*people, "bak-stranger"])
    A, B = server("Rights A", "admin"), server("Rights B", "admin")
    ready(A), ready(B)
    for who, rights in people.items():
        do("rights", A, who, rights)
    # Paused, so that no backup can begin by itself.
    place = do("php", "return \\Backups\\Place::query()->create(['name' => 'Rights', 'kind' => 'local', 'active' => false, 'config' => ['folder' => 'rights', 'encryption' => 'SECRET-PART']])->id;")
    part = do("php", f"return \\Backups\\Part::query()->create(['place_id' => {place}, 'number' => 1, 'node_id' => 1])->id;")
    mine, more, other = row(A, "mine"), row(A, "more"), row(B, "other")
    plan = {"plan": {"kind": "daily", "at": "04:00", "zone": "Europe/Vienna"}, "keep": {"days": 7, "weeks": 4, "months": 6, "hand": True}, "ignored": "", "databases": True}
    wish = {"paths": ["a"], "how": "beside", "stop": False, "start": False, "safety": False, "databases": []}
    pack = {"path": "a", "folder": False}
    # Route, body, and who may get past the door; admin always.
    routes = [
        ("GET", "", {}, ["bak-viewer", "bak-maker", "bak-restorer", "bak-deleter", "bak-loader", "bak-planner"]),
        ("POST", "", {"note": "x"}, ["bak-maker"]),
        ("PUT", "/plan", plan, ["bak-planner"]),
        ("POST", "/preview", plan, ["bak-planner"]),
        ("POST", "/delete", {"ids": []}, ["bak-deleter"]),
        ("PATCH", f"/{mine}", {"locked": True}, ["bak-maker"]),
        ("PATCH", f"/{mine}", {"locked": False}, ["bak-deleter"]),
        ("PATCH", f"/{mine}", {"note": "x"}, ["bak-maker"]),
        ("GET", f"/{mine}/files", {"folder": ".."}, ["bak-restorer", "bak-loader"]),
        ("GET", f"/{mine}/compare", {"with": mine}, ["bak-restorer", "bak-loader"]),
        ("POST", f"/{mine}/restore", {**wish, "paths": ["../a"]}, ["bak-restorer"]),
        ("POST", f"/{mine}/pack", {**pack, "path": "../a"}, ["bak-loader"]),
        ("GET", "/targets", {}, ["bak-loader"]),
    ]
    for method, path, body, may in routes:
        name = f"{method} {path} {json.dumps(body)[:40]}"
        is_(f"nobody {name}", 401, ask(None, method, url(A, path), body)[0])
        is_(f"stranger {name}", 404, ask("bak-stranger", method, url(A, path), body)[0])
        for who in people:
            status = ask(who, method, url(A, path), body)[0]
            is_(f"{who} {name}", who in may, status not in (403, 404))
    if stores:
        print("  not asked: whether nothing is begun without a storage, because this panel has one for every server")
        ready_again()
    else:
        is_("no work was begun", 0, busy())
    before = busy()

    # Never a backup of another server.
    for method, path, body in [("PATCH", "", {"note": "x"}), ("GET", "/files", {}), ("GET", "/compare", {"with": mine}), ("POST", "/restore", wish), ("POST", "/pack", pack)]:
        is_(f"other server {method} {path}", 404, ask("admin", method, url(A, f"/{other}{path}"), body)[0])
    is_("compare with one of another server", 404, ask("admin", "GET", url(A, f"/{mine}/compare"), {"with": other})[0])
    ask("admin", "POST", url(A, "/delete"), {"ids": [other]})
    is_("another server's cannot be deleted", 1, do("sql", "select count(*) n from bakplus_backups where id = ?", [other])[0]["n"])
    is_("into a server that is not theirs", 404, ask("bak-loader", "POST", url(A, f"/{mine}/restore"), {**wish, "server": B})[0])
    is_("restorers cannot carry files elsewhere", 403, ask("bak-restorer", "POST", url(A, f"/{mine}/restore"), {**wish, "server": B})[0])
    is_("exact needs the right to delete", 403, ask("bak-restorer", "POST", url(A, f"/{mine}/restore"), {**wish, "paths": [], "how": "exact"})[0])
    is_("all without a way back, too", 403, ask("bak-restorer", "POST", url(A, f"/{mine}/restore"), {**wish, "paths": [], "how": "over"})[0])
    is_("databases have a right of their own", 403, ask("bak-restorer", "POST", url(A, f"/{mine}/restore"), {**wish, "how": "over", "safety": True, "databases": ["s1_shop"]})[0])
    for path in ("..", "a/../../b", ".backups-plus", ".backups-plus/databases/s1_shop.sql", "a\0b"):
        is_(f"path {path!r} in restore", 422, ask("admin", "POST", url(A, f"/{mine}/restore"), {**wish, "paths": [path]})[0])
        is_(f"path {path!r} in pack", 422, ask("admin", "POST", url(A, f"/{mine}/pack"), {**pack, "path": path})[0])
        is_(f"path {path!r} in files", 422, ask("admin", "GET", url(A, f"/{mine}/files"), {"folder": path})[0])
    is_("still no work", before, busy())

    # Wrong input.
    for bad in ({}, {**wish, "paths": "a"}, {**wish, "paths": [["a"]]}, {**wish, "how": "sideways"}, {**wish, "how": "exact"}, {**wish, "server": "x"}, {**wish, "paths": ["x" * 5000]}, {**wish, "stop": "maybe"}):
        is_(f"restore {json.dumps(bad)[:60]}", 422, ask("admin", "POST", url(A, f"/{mine}/restore"), bad)[0])
    for bad in ({}, {"ids": []}, {"ids": "x"}, {"ids": ["x"]}, {"ids": list(range(300))}):
        is_(f"delete {json.dumps(bad)[:40]}", 422, ask("admin", "POST", url(A, "/delete"), bad)[0])
    for change in ({"kind": "sometimes"}, {"at": "25:00"}, {"at": None}, {"zone": "Mars/Base"}, {"kind": "weekly"}, {"kind": "weekly", "days": [8]}, {"kind": "hours"}, {"kind": "hours", "every": 0}):
        is_(f"plan {change}", 422, ask("admin", "PUT", url(A, "/plan"), {**plan, "plan": {**plan["plan"], **change}})[0])
    for change in ({"days": -1}, {"days": "x"}, {"hand": None}):
        is_(f"keep {change}", 422, ask("admin", "PUT", url(A, "/plan"), {**plan, "keep": {**plan["keep"], **change}})[0])
    is_("a note too long", 422, ask("admin", "PATCH", url(A, f"/{mine}"), {"note": "x" * 201})[0])
    if not stores:
        is_("no storage, no backup", 422, ask("admin", "POST", url(A), {"note": "x"})[0])

    # Locked ones stay.
    is_("lock", 200, ask("bak-maker", "PATCH", url(A, f"/{more}"), {"locked": True})[0])
    is_("locked is not deleted", 422, ask("bak-deleter", "POST", url(A, "/delete"), {"ids": [more]})[0])
    is_("the maker cannot unlock", 403, ask("bak-maker", "PATCH", url(A, f"/{more}"), {"locked": False})[0])

    # The plan is kept, the preview says what goes, a limit of the owner holds.
    is_("plan", 200, ask("bak-planner", "PUT", url(A, "/plan"), plan)[0])
    _, got = ask("bak-planner", "POST", url(A, "/preview"), plan)
    is_("preview", (3, 2), (len(got["next"]), len(got["backups"])))
    is_("limits", 200, ask("admin", "PATCH", f"{ADMIN}/servers/{A}", {"count": 5, "space": None, "hours": 48})[0])
    is_("too often", 422, ask("bak-planner", "PUT", url(A, "/plan"), plan)[0])
    is_("and the plan there was gave way", 48, ask("admin", "GET", url(A))[1]["care"]["plan"].get("every"))

    # What never leaves the panel.
    everything = json.dumps([ask(who, "GET", url(A))[1] for who in ("admin", "bak-viewer")] + [ask("admin", "GET", ADMIN)[1], ask("admin", "GET", f"{ADMIN}/servers")[1]])
    is_("no secret in an answer", False, "SECRET-PART" in everything)
    is_("no secret in the table", False, "SECRET-PART" in json.dumps(do("sql", "select * from bakplus_places")))

    # Suspended: people do not get in at all.
    do("sql", "update servers set status = 'suspended' where uuid = ?", [A])
    is_("suspended", True, ask("bak-maker", "GET", url(A))[0] in (403, 409))
    do("sql", "update servers set status = null where uuid = ?", [A])

    # The pages of the owner.
    for method, path, body in [("GET", "", {}), ("GET", "/servers", {}), ("PATCH", f"/servers/{A}", {}), ("POST", f"/servers/{A}/backup", {}), ("DELETE", f"/gone/{A}", {}), ("POST", "/places", {}), ("PATCH", f"/places/{place}", {}), ("DELETE", f"/places/{place}", {}), ("POST", f"/places/{place}/kept", {}), ("POST", f"/places/{place}/test", {}), ("POST", f"/places/{place}/check", {}), ("POST", f"/places/{place}/found", {}), ("POST", f"/places/{place}/hand", {}), ("PUT", "/order", {}), ("PUT", "/games", {})]:
        is_(f"owner page, nobody {method} {path}", 401, ask(None, method, ADMIN + path, body)[0])
        is_(f"owner page, planner {method} {path}", 403, ask("bak-planner", method, ADMIN + path, body)[0])
    s3 = {"name": "x", "kind": "s3", "active": True, "nodes": [], "eggs": [], "second_id": None, "config": {"address": "https://s3.example.com/a", "region": "", "key": "k", "secret": "s", "in_path": True}}
    for bad in ({}, {**s3, "kind": "ftp"}, {**s3, "config": {**s3["config"], "address": "file:///etc"}}, {**s3, "config": {**s3["config"], "address": ""}}, {**s3, "nodes": [99999]}, {**s3, "second_id": 99999}, {**s3, "kind": "local", "config": {"folder": "../x"}}, {**s3, "kind": "sftp", "config": {"host": "a", "port": 0, "user": "x", "folder": "y", "password": "z"}}, {**s3, "kind": "sftp", "config": {"host": "a", "port": 22, "user": "x", "folder": "y"}}):
        is_(f"storage {json.dumps(bad)[:90]}", 422, ask("admin", "POST", f"{ADMIN}/places", bad)[0])
    for bad in ({}, {"games": [{"eggs": [], "before": [], "after": []}]}, {"games": [{"eggs": [1], "before": ["a\nb"], "after": []}]}, {"games": [{"eggs": [99999], "before": [], "after": []}]}):
        is_(f"games {json.dumps(bad)[:60]}", 422, ask("admin", "PUT", f"{ADMIN}/games", bad)[0])
finally:
    for one in (A, B):
        if one:
            do("sql", "delete from bakplus_runs where uuid = ?", [one])
            do("sql", "delete from bakplus_backups where uuid = ?", [one])
            do("delete", one)
            do("sql", "delete from bakplus_cares where uuid = ?", [one])
    if place:
        do("sql", "delete from bakplus_places where id = ?", [place])
        do("sql", "delete from bakplus_parts where place_id = ?", [place])
    do("away", "bak-%")
end()
