"""What the page says is so: sizes, reasons, who sees them; and backups that are found again with their databases. python tests/honest.py [number …]"""
import re
import secrets
from stage import *

KEEP = {"days": 1, "weeks": 0, "months": 0, "hand": False}
PLAN = {"kind": "off", "zone": "UTC"}


def sizes():
    A = new("sizes")
    sh(NODE, f"cd '{folder(A)}'; rm -rf ./* ./.[!.]*; true")
    do("put", A, "/a.txt", "a file of twenty-six bytes")
    _, row = backup(A)
    is_("a small one has its size", (1, 26), (row["files"], row["size"]))
    is_("and something was stored", True, row["added"] > 0)
    _, row = backup(A)
    is_("the same again keeps its size", (1, 26), (row["files"], row["size"]))
    is_("the space it takes", True, page(A)["space"] > 0)


def reasons():
    A = server(f"Loss reasons {N}")
    servers.append(A)
    for _ in range(90):
        if do("status", A) is None:
            break
        time.sleep(1)
    run, _ = backup(A)
    shown = page(A)
    print(f"  a server that never ran: {run['status']} {run['code']}: {shown['care']['failed']}")
    if run["status"] == "failed":
        is_("the reason", "no_files", run["code"])
        is_("says what to do", True, "Start it once" in shown["care"]["failed"])
        do("people", [WHO])
        do("rights", A, WHO, ["ext.backups-plus.view"])
        seen = ask(WHO, "GET", url(A))[1]
        is_("who may only look sees that it failed, not why", (1, "", [None]), (seen["care"]["failures"], seen["care"]["failed"], list({one["message"] for one in seen["runs"]})))
    ready(A)
    do("put", A, "/a.txt", "x")
    backup(A)
    after = page(A)
    is_("solved, so it is gone", (0, None, []), (after["care"]["failures"], after["care"]["failed"], [one["kind"] for one in after["runs"] if one["status"] == "failed"]))


def found():
    """A panel that is no more: its storage is added to a new one, which has other keys."""
    one, key = place("lostpanel")
    A, B = new("found"), new("heir")
    name, other = database(A, "found"), database(B, "heir")
    sql(f"create table {name}.t (id int); insert into {name}.t values (7)")
    do("put", A, "/a.txt", "old")
    _, row = backup(A)
    is_("a database is in it", [name], row["databases"])
    dumps = do("php", "return \\Backups\\Dumps::key();")
    do("php", f"\\Pterodactyl\\Facades\\Extensions::settings('backups-plus')->setSecret('dump_key', '{secrets.token_hex(32)}'); return 1;")
    try:
        is_("the storage goes", 204, ask("admin", "DELETE", f"{ADMIN}/places/{one}")[0])
        body = {"name": f"Loss back {N}", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "config": {"folder": f"loss-lostpanel-{N}"}}
        status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "encryption": secrets.token_hex(32)})
        is_("with a wrong key", 422, status)
        status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "encryption": key})
        is_("with the old key", 201, status)
        back_id = got["id"]
        places.append(back_id)
        tick()
        until(lambda: page(A)["count"], 1, 60)
        mine = page(A)["backups"][0]
        is_("found, locked until somebody decides", (True, True, [name]), (mine["found"], mine["locked"], mine["databases"]))
        sql(f"update {name}.t set id = 8")
        do("put", A, "/a.txt", "now")
        run = back(A, mine["id"], how="over", databases=[name])
        is_("without the old key of the databases it says so", ("failed", "database_key"), (run["status"], run["code"]))
        is_("and nothing was touched, no file either", ("8", "now", []), (sql(f"select id from {name}.t"), sh(NODE, f"cat '{folder(A)}/a.txt'"), run["data"].get("remarks", [])))
        ask("admin", "DELETE", f"{ADMIN}/places/{back_id}")
        status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "encryption": key, "dumps": dumps})
        is_("with both keys", 201, status)
        places.append(got["id"])
        tick()
        # The one from the panel of before and the safety backup of the try just now.
        until(lambda: page(A)["count"], 2, 60)
        run = back(A, page(A)["backups"][-1]["id"], how="over", databases=[name])
        is_("both keys bring it back", ("done", "7"), (run["status"], sql(f"select id from {name}.t")))
    finally:
        do("php", f"\\Pterodactyl\\Facades\\Extensions::settings('backups-plus')->setSecret('dump_key', '{dumps}'); return 1;")


def language():
    """Sentences that PHP writes are in the language of the reader too, on our routes, the panel's routes and from the queue."""
    A = new("language")
    do("people", [WHO])
    do("rights", A, WHO, ["ext.backups-plus.view", "ext.backups-plus.make", "ext.backups-plus.plan", "file.read", "file.read-content", "control.start"])
    do("sql", "update users set language = 'ar' where username = ?", [WHO])
    arabic = lambda text: bool(re.search("[\u0600-\u06ff]", str(text)))
    said = lambda what, text: is_(f"{what}: {str(text)[:90]}", True, arabic(text))
    do("sql", "update bakplus_places set active = 0")
    try:
        said("no storage", (ask(WHO, "GET", url(A))[1].get("trouble") or {}).get("message"))
        said("make without a storage", ask(WHO, "POST", url(A), {})[1])
    finally:
        do("sql", "update bakplus_places set active = 1")
    said("no right", ask(WHO, "POST", url(A, "/delete"), {"ids": [1]})[1])
    said("a wrong number", ask(WHO, "PUT", url(A, "/plan"), {"plan": PLAN, "keep": {**KEEP, "days": "six"}, "ignored": None, "databases": True})[1])
    said("our closed folder on the panel's own route", ask(WHO, "GET", f"/api/client/servers/{A}/files/contents", {"file": "/.backups-plus/x"})[1])
    do("sql", "insert into bakplus_runs (uuid, node_id, kind, status, step, data, created_at, updated_at) values (?, 1, 'restore', 'running', 'begin', ?, utc_timestamp(), utc_timestamp())", [A, json.dumps({"how": "over"})])
    said("start while something is brought back", ask(WHO, "POST", f"/api/client/servers/{A}/power", {"signal": "start"})[1])
    do("sql", "delete from bakplus_runs where uuid = ?", [A])
    do("sql", "update users set root_admin = 1 where username = ?", [WHO])
    said("a storage that does not answer, from the queue", ask(WHO, "POST", f"{ADMIN}/places", {"name": f"Loss ar {N}", "kind": "sftp", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"host": f"{BENCH}-panel-1", "port": 80, "user": "x", "folder": "y", "password": "z"}})[1])
    do("sql", "update users set root_admin = 0 where username = ?", [WHO])
    words = do("php", "return array_map(fn ($l) => count(require \"/app/extensions/backups-plus/resources/lang/$l/panel.php\"), ['ar', 'de', 'fr', 'es', 'ru', 'zh-Hans', 'zh']);")
    is_("rights and settings for Languages in every language", (1, True), (len(set(words)), words[0] > 20))


def one_key():
    """A process that lives for hours must not make a second key over the one that was made since."""
    setting = "(new \\Pterodactyl\\Services\\Extensions\\ExtensionSettings('backups-plus'))"
    was = do("php", "return \\Backups\\Dumps::key();")
    other = secrets.token_hex(32)
    boot = "require '/app/vendor/autoload.php'; (require '/app/bootstrap/app.php')->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); "
    try:
        subprocess.run(["docker", "exec", PANEL, "php", "-r", f"{boot}{setting}->setSecret('dump_key', '{other}');"], env=env, check=True)
        is_("the key of now, not the one it remembers", True, do("php", f"return \\Backups\\Dumps::key() === '{other}';"))
    finally:
        do("php", f"{setting}->setSecret('dump_key', '{was}'); return 1;")


def addresses():
    body = {"name": f"Loss s3 {N}", "kind": "s3", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None}
    s3 = {"address": "http://192.168.192.9:9000/box/x", "region": "", "key": "a", "secret": "bbbbbbbb", "in_path": True}
    status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "config": s3})
    is_("http without the owner's word", 422, status)
    print("  ", json.dumps(got, ensure_ascii=False)[:200])
    began = time.time()
    status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "config": {**s3, "own_network": True}})
    is_("nobody there", (422, False), (status, "restic" in json.dumps(got).lower()))
    print(f"   after {round(time.time() - began)} s:", json.dumps(got, ensure_ascii=False)[:300])
    status, got = ask("admin", "POST", f"{ADMIN}/places", {**body, "kind": "sftp", "config": {"host": f"{BENCH}-panel-1", "port": 80, "user": "x", "folder": "y", "password": "z"}})
    is_("SFTP where none is", (422, False), (status, "restic" in json.dumps(got).lower()))
    print("  ", json.dumps(got, ensure_ascii=False)[:400])


def limits():
    A = new("limits")
    fill = sh(NODE, f"cd '{folder(A)}'; mkdir many; cd many; i=0; while [ $i -lt 3000 ]; do echo $i > f$i; i=$((i+1)); done")
    _, row = backup(A)
    look = lambda: ask("admin", "GET", url(A, f"/{row['id']}/files"), {"folder": "many"})
    status, got = look()
    is_("many files", (200, True), (status, len(got["items"]) >= 1000))
    me = do("sql", "select id from users where username = 'admin'")[0]["id"]
    do("php", f"return \\Illuminate\\Support\\Facades\\Cache::lock('bakplus:look:{me}', 30)->get();")
    is_("one look per person at a time", (429, "one_look"), (lambda s, g: (s, g.get("code")))(*look()))
    do("php", f"\\Illuminate\\Support\\Facades\\Cache::lock('bakplus:look:{me}')->forceRelease(); return 1;")
    is_("then again", 200, look()[0])


play([("sizes", sizes), ("reasons", reasons), ("found again", found), ("language", language), ("one key", one_key), ("addresses", addresses), ("limits", limits)])
