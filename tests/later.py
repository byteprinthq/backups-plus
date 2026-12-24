"""What waits is asked again: the rights of the person, and settings that were changed while the worker runs. python tests/later.py"""
from kit import *

N = str(int(time.time()))
A = B = place = None
WHO = f"bak-later-{N}"
ADMIN = "/api/admin/extensions/backups-plus"
url = lambda uuid, rest="": f"/api/client/servers/{uuid}/extensions/backups-plus{rest}"
games = ask("admin", "GET", ADMIN)[1]["games"]


def busy():
    """A backup of the other server that takes a while: only one at a time on a node, so what follows waits."""
    sh(NODE, f"cd '{folder(B)}'; for i in 1 2 3 4 5 6; do dd if=/dev/urandom of=big$i bs=1M count=100 2>/dev/null; done")
    return ask("admin", "POST", url(B), {})[1]["run"]["id"]


try:
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Later {N}", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"folder": f"later-{N}"}})
    place = got["id"]
    do("sql", "update bakplus_places set sort = 0 where id = ?", [place])
    A, B = server(f"Later A {N}"), server(f"Later B {N}")
    ready(A)
    ready(B)
    do("put", A, "/a.txt", "one")
    saved = wait(ask("admin", "POST", url(A), {})[1]["run"]["id"])["data"]["saved"]
    do("put", A, "/a.txt", "two")
    do("people", [WHO])
    rights = ["ext.backups-plus.view", "ext.backups-plus.make", "ext.backups-plus.restore", "ext.backups-plus.download", "ext.backups-plus.delete", "file.read", "file.read-content", "file.create", "file.update", "file.delete", "control.stop", "control.start"]
    wish = {"paths": ["a.txt"], "how": "over", "stop": False, "start": False, "safety": False, "databases": []}
    asks = [("restore", f"/{saved}/restore", wish, rights[:3]), ("backup", "", {}, rights[:1]), ("download", f"/{saved}/pack", {"path": "a.txt", "folder": False}, rights[:3]), ("delete", "/delete", {"ids": [saved]}, rights[:4])]
    for what, path, body, left in asks:
        do("rights", A, WHO, rights)
        first = busy()
        status, got = ask(WHO, "POST", url(A, path), body)
        is_(f"{what} is taken", 202, status)
        run = do("sql", "select max(id) id from bakplus_runs where uuid = ?", [A])[0]["id"]
        is_(f"{what} waits", "waiting", do("run", run)["status"])
        do("rights", A, WHO, left if what != "restore" else ["ext.backups-plus.view"])
        ended = wait(run)
        is_(f"{what} without the right any more", ("failed", "right_gone"), (ended["status"], ended["code"]))
        wait(first)
    is_("nothing was brought back", "two", sh(NODE, f"cat '{folder(A)}/a.txt'"))
    is_("nothing was deleted", 1, do("sql", "select count(*) n from bakplus_backups where id = ?", [saved])[0]["n"])
    do("rights", A, WHO, rights)
    first = busy()
    run = ask(WHO, "POST", url(A, f"/{saved}/restore"), wish)[1]["run"]["id"]
    do("away", WHO)
    is_("the person is gone", ("failed", "right_gone"), (lambda r: (r["status"], r["code"]))(wait(run)))
    wait(first)

    shown = lambda: [run["kind"] for run in ask("admin", "GET", url(A))[1]["runs"] if run["status"] == "failed" and run["kind"] == "backup"]
    is_("the failed backup is shown", ["backup"], shown())
    wait(ask("admin", "POST", url(A), {})[1]["run"]["id"])
    is_("and no longer after a good one", [], shown())

    # The worker lives for hours. What the owner changes counts for the next backup.
    egg = do("sql", "select egg_id from servers where uuid = ?", [A])[0]["egg_id"]
    do("put", A, "/game.py", open(os.path.join(HERE, "game.py"), encoding="utf8").read())
    do("power", A, "start")
    until(lambda: do("state", A), "running")
    for word in ("save-on", "say again"):
        is_("commands are saved", 200, ask("admin", "PUT", f"{ADMIN}/games", {"games": [{"eggs": [egg], "before": ["save-off"], "wait": None, "after": [word]}]})[0])
        ended = wait(ask("admin", "POST", url(A), {})[1]["run"]["id"])
        is_(f"the worker knows {word}", ("done", [word]), (ended["status"], ended["data"].get("after")))
finally:
    ask("admin", "PUT", f"{ADMIN}/games", {"games": games})
    do("away", WHO)
    for one in (A, B):
        if one:
            do("delete", one)
            do("sql", "delete from bakplus_backups where uuid = ?", [one])
            do("sql", "delete from bakplus_runs where uuid = ?", [one])
            do("sql", "delete from bakplus_cares where uuid = ?", [one])
    if place:
        ask("admin", "DELETE", f"{ADMIN}/places/{place}")
        sh(NODE, f"rm -rf /var/lib/byteprint-node/backups/later-{N}")
end()
