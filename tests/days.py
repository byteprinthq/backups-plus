"""What happens over the days: turns, stopping, a silent game, plans, rules, limits, suspended servers, reinstalls.
python tests/days.py"""
import time
from kit import *

ADMIN = "/api/admin/extensions/backups-plus"
A = B = place = None


def url(server, rest=""):
    return f"/api/client/servers/{server}/extensions/backups-plus{rest}"


def backup(server, note=None):
    status, got = ask("admin", "POST", url(server), {"note": note})
    return (status, got["run"]["id"]) if status == 202 else (status, got.get("code"))


def made(server, note=None):
    run = wait(backup(server, note)[1])
    if not is_("made", ("done", None), (run["status"], run["code"])):
        print("  ", run)


def runs(kind="backup"):
    return do("sql", "select id, uuid, status, data from bakplus_runs where uuid in (?, ?) and kind = ? order by id", [A, B, kind])


try:
    for row in do("sql", "select uuid from servers where name like 'Days %'"):
        do("delete", row["uuid"])
    A, B = server("Days A"), server("Days B")
    ready(A), ready(B)
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": "Days", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"folder": f"days-{int(time.time())}"}})
    is_("storage", 201, status)
    place = got["id"]
    do("sql", "update bakplus_places set sort = 0 where id = ?", [place])
    for one in (A, B):
        sh(NODE, f"cd '{folder(one)}'; for i in 1 2 3 4 5 6; do dd if=/dev/urandom of=big$i bs=1M count=60 2>/dev/null; done")

    # Turns: one at a time on a node.
    a, b = backup(A)[1], backup(B)[1]
    both, waited, until_ = 0, False, time.time() + 300
    while time.time() < until_:
        now = [row["status"] for row in runs()]
        both += now.count("running") > 1
        waited |= "waiting" in now and "running" in now
        if set(now) == {"done"}:
            break
        time.sleep(0.4)
    is_("both done", ["done", "done"], [row["status"] for row in runs()])
    is_("never two at once, one waited", (0, True), (both, waited))
    # A second one for the same server while one is on its way.
    first = backup(A)
    is_("one at a time for a server", (202, 409), (first[0], backup(A)[0]))
    wait(first[1])

    # Stopping.
    sh(NODE, f"cd '{folder(A)}'; for i in 1 2 3 4 5 6; do dd if=/dev/urandom of=big$i bs=1M count=100 2>/dev/null; done")
    before = ask("admin", "GET", url(A))[1]["count"]
    run = backup(A)[1]
    until(lambda: do("run", run)["step"], "saving", 60)
    is_("stop", True, ask("admin", "POST", url(A, f"/runs/{run}/stop"))[0] in (200, 202, 204))
    ended = wait(run)
    print("  stopped:", ended["status"], ended["code"], ended["step"])
    is_("nothing new after stopping", before + (ended["status"] == "done"), ask("admin", "GET", url(A))[1]["count"])
    is_("stopping is no failure", 0, ask("admin", "GET", url(A))[1]["care"]["failures"])
    sh(NODE, f"cd '{folder(A)}'; rm big*; cd '{folder(B)}'; rm big*")

    # A game that does not answer.
    do("put", A, "/game.py", open(f"{HERE}/game.py", encoding="utf8").read())
    do("put", A, "/mute", "")
    do("power", A, "start")
    is_("game runs", True, until(lambda: do("state", A), "running"))
    time.sleep(2)
    ended = wait(backup(A, "mute")[1])
    is_("saved all the same, and says so", ("done", True), (ended["status"], "not_confirmed" in ended["data"].get("remarks", [])))
    is_("and let go", "save-on", sh(NODE, f"tail -n1 '{folder(A)}/heard.txt'").split()[-1])

    # A reinstall while something is brought back is refused.
    saved = ask("admin", "GET", url(A))[1]["backups"][0]["id"]
    status, got = ask("admin", "POST", url(A, f"/{saved}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": False, "databases": [], "second": False})
    until(lambda: do("run", got["run"]["id"])["status"], "running", 30)
    status, said = ask("admin", "POST", f"/api/client/servers/{A}/settings/reinstall")
    still = do("run", got["run"]["id"])["status"]
    print("  reinstall:", status, (said or {}).get("errors", [{}])[0].get("detail"), still)
    if still == "running":
        is_("no reinstall meanwhile", True, status >= 400)
    is_("restore ends", "done", wait(got["run"]["id"])["status"])
    if do("status", A) is not None:
        until(lambda: do("status", A), None, 60)

    # The clock of the panel itself makes the planned one.
    plan = {"plan": {"kind": "daily", "at": "04:00", "zone": "Europe/Vienna"}, "keep": {"days": 3, "weeks": 2, "months": 0, "hand": True}, "ignored": "", "databases": True}
    is_("plan", 200, ask("admin", "PUT", url(A, "/plan"), plan)[0])
    do("sql", "update bakplus_cares set next_at = now() where uuid = ?", [A])
    is_("made by the clock", True, until(lambda: len([row for row in ask("admin", "GET", url(A))[1]["backups"] if row["kind"] == "plan"]), 1, 200))
    following = str(do("sql", "select next_at from bakplus_cares where uuid = ?", [A])[0]["next_at"])
    print("  next:", following)
    is_("next is at four in Vienna", "03:00:00", following[11:19])

    # Suspended: no backup, no failure, the plan goes on.
    do("sql", "update servers set status = 'suspended' where uuid = ?", [A])
    do("sql", "update bakplus_cares set next_at = date_sub(now(), interval 1 minute) where uuid = ?", [A])
    many = len(runs())
    is_("moved on", True, until(lambda: do("sql", "select next_at > now() n from bakplus_cares where uuid = ?", [A])[0]["n"], 1, 100))
    is_("nothing while suspended", many, len(runs()))
    do("sql", "update servers set status = null where uuid = ?", [A])

    # The rules: what the preview says is what happens.
    have = do("sql", "select id from bakplus_backups where uuid = ? order by id", [A])
    for _ in range(9 - len(have)):
        sh(NODE, f"date > '{folder(A)}/day.txt'")
        made(A)
    have = [row["id"] for row in do("sql", "select id from bakplus_backups where uuid = ? order by id", [A])]
    for back, id in enumerate(reversed(have)):
        do("sql", "update bakplus_backups set made_at = date_sub(now(), interval ? day), kind = 'plan' where id = ?", [back * 2, id])
    ask("admin", "PATCH", url(A, f"/{have[0]}"), {"locked": True})
    seen = ask("admin", "POST", url(A, "/preview"), plan)[1]["backups"]
    stay = sorted(row["id"] for row in seen if not row["gone"])
    print("  rules:", len(seen), "there,", len(stay), "stay")
    is_("some go, the locked and the newest stay", (True, True, True), (len(stay) < len(seen), have[0] in stay, have[-1] in stay))
    made(A)
    until(lambda: do("sql", "select count(*) n from bakplus_runs where uuid = ? and kind = 'forget' and status in ('waiting','running')", [A])[0]["n"], 0, 120)
    time.sleep(2)
    left = sorted(row["id"] for row in do("sql", "select id from bakplus_backups where uuid = ?", [A]))
    # The new one is today's now.
    is_("what the preview said", set(stay) - {have[-1]}, set(left[:-1]) - {have[-1]})

    # Limits.
    is_("limit", 200, ask("admin", "PATCH", f"{ADMIN}/servers/{B}", {"count": 2, "space": None, "hours": None})[0])
    sh(NODE, f"cd '{folder(B)}' && find . -mindepth 1 -delete")
    empty = wait(backup(B)[1])
    is_("an empty server is told so", ("failed", "no_files"), (empty["status"], empty["code"]))
    sh(NODE, f"echo 1 > '{folder(B)}/one.txt'")
    made(B, "two")
    is_("number is full", (422, "count_full"), backup(B))
finally:
    for one in (A, B):
        if one:
            do("delete", one)
            do("sql", "delete from bakplus_runs where uuid = ?", [one])
            do("sql", "delete from bakplus_backups where uuid = ?", [one])
            do("sql", "delete from bakplus_space where host = ?", [one])
            do("sql", "delete from bakplus_cares where uuid = ?", [one])
    if place:
        do("sql", "delete from bakplus_places where id = ?", [place])
        sh(NODE, "rm -rf /var/lib/byteprint-node/backups/days-*")
end()
