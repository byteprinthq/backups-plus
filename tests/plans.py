"""With the extension Plans on the same panel: closed servers, and a longer gap between planned backups."""
from stage import *

PLANS = "/api/admin/extensions/plans"
KEEP = {"days": 7, "weeks": 0, "months": 0, "hand": True}


def book(server_id, mode, limits):
    got = ask("admin", "GET", PLANS)[1]
    now = dict(got["books"] or {}).get("backups-plus") or {"version": 0}
    data = now.get("data") or {}
    data = {"plans": data.get("plans") or [], "rest": data.get("rest") or {}, "servers": dict(data.get("servers") or {})}
    data["servers"].pop(str(server_id), None)
    if mode:
        data["servers"][str(server_id)] = {"mode": mode, "limits": limits}
    status, said = ask("admin", "PUT", f"{PLANS}/books", {"books": {"backups-plus": {"version": now["version"], "data": data}}})
    is_("Plans takes it", 200, status)


def closed():
    A = new("plans")
    ident = do("sql", "select id from servers where uuid = ?", [A])[0]["id"]
    plan = lambda every: ask("admin", "PUT", url(A, "/plan"), {"plan": {"kind": "hours", "every": every, "zone": "UTC"}, "keep": KEEP, "ignored": None, "databases": True})
    sh(NODE, f"echo hello > '{folder(A)}/a.txt'")
    _, row = backup(A)
    is_("every two hours is fine", 200, plan(2)[0])
    try:
        book(ident, "open", {"hours": 12})
        is_("Plans makes the gap longer", (422, "too_often"), (lambda s, g: (s, g.get("code")))(*plan(2)))
        is_("twelve hours is fine", 200, plan(12)[0])
        book(ident, "closed", {})
        is_("a closed page", 403, ask("admin", "GET", url(A))[0])
        do("sql", "update bakplus_cares set next_at = date_sub(utc_timestamp(), interval 1 minute) where uuid = ?", [A])
        subprocess.run(["docker", "exec", "-u", "nginx", f"{BENCH}-panel-1", "php", "artisan", "backups-plus:tick"], env=env, check=True, capture_output=True)
        is_("closed: nothing new is begun", 0, do("sql", "select count(*) n from bakplus_runs where uuid = ? and kind = 'backup' and status in ('waiting', 'running')", [A])[0]["n"])
        is_("the next time is in the future", 1, do("sql", "select next_at > utc_timestamp() n from bakplus_cares where uuid = ?", [A])[0]["n"])
        is_("the backup stays", 1, do("sql", "select count(*) n from bakplus_backups where id = ?", [row["id"]])[0]["n"])
    finally:
        book(ident, None, {})
    is_("open again, with its backup", [row["id"]], [one["id"] for one in page(A)["backups"]])


play([("closed", closed)])
