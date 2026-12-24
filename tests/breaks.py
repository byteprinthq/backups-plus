"""Everything that can break while a backup is made or brought back: the queue, the program on the node, the storage, the disk. Afterwards it
is either done and right, or it says that it is not. python tests/breaks.py [number …]"""
import secrets
from stage import *



def docker(*args):
    return subprocess.run(["docker", *args], env=env, capture_output=True, encoding="utf8").stdout.strip()


def kill_queue():
    docker("exec", PANEL, "pkill", "-9", "-f", "queue:work")


def kill_node():
    docker("kill", NODE), time.sleep(1), docker("start", NODE)


def watch(run, step, act, seconds=420):
    """Does it once when the run comes to this step. Says whether it came by."""
    until_, hit = time.time() + seconds, False
    while time.time() < until_:
        now = do("run", run)
        if not hit and now["step"] == step:
            act()
            hit = True
        if now["status"] not in ("waiting", "running"):
            return hit, now
        time.sleep(0.15)
    raise RuntimeError(f"run {run} does not end: {now}")


def fill(uuid, megabytes):
    sh(NODE, f"cd '{DATA}/{uuid}'; for i in $(seq {megabytes // 20}); do dd if=/dev/urandom of=big$i bs=1M count=20 2>/dev/null; done")


def kills():
    A = new("kills")
    name = database(A, "kill")
    sql(f"create table {name}.t (id int); insert into {name}.t values (1)")
    fill(A, 400)
    do("put", A, "/world.txt", "then")
    _, good = backup(A)
    was = sums(A)
    for victim, kill in (("queue", kill_queue), ("node", kill_node)):
        for step in ("dumping", "sending", "save", "saving", "proving", "end"):
            sh(NODE, f"cd '{DATA}/{A}'; dd if=/dev/urandom of=big1 bs=1M count=20 2>/dev/null; dd if=/dev/urandom of=big2 bs=1M count=20 2>/dev/null")
            hit, run = watch(ask("admin", "POST", url(A), {})[1]["run"]["id"], step, kill)
            is_(f"{victim} killed at {step}: a backup all the same", "done", run["status"])
            row = next((one for one in page(A)["backups"] if one["id"] == run["data"].get("saved")), {})
            print(f"  backup, {victim}, {step}{'' if hit else ' (not seen)'}: {run['status']} {run['code'] or ''} incomplete {row.get('incomplete')}, {row.get('databases')}")
            if run["status"] == "done" and not row["incomplete"]:
                is_("its database is in it", [name], row["databases"])
            is_("nothing left behind", "", sh(NODE, f"ls -A '{DATA}/{A}/.backups-plus' 2>/dev/null || true").strip())
        for step in ("saving", "fetching", "collect", "bringing", "importing"):
            do("put", A, "/world.txt", "now")
            sql(f"update {name}.t set id = 2")
            before = sums(A)
            run = ask("admin", "POST", url(A, f"/{good['id']}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": True, "databases": [name], "second": False, "server": None})[1]["run"]["id"]
            hit, run = watch(run, step, kill)
            after, base = sums(A), sql(f"select id from {name}.t")
            state = "then" if (after, base) == (was, "1") else "now" if (after, base) == (before, "2") else "mixed"
            print(f"  back, {victim}, {step}{'' if hit else ' (not seen)'}: {run['status']} {run['code'] or ''} {run['data'].get('remarks')}, the server is as {state}")
            if run["status"] == "done":
                is_(f"{victim} killed at {step}: done means as it was then", "then", state)
            else:
                said = "half" in run["data"].get("remarks", []) or run["code"] == "databases_left"
                # Once the node was told to begin nobody knows how far it came: then "may be mixed" is right even if nothing was changed yet.
                is_(f"{victim} killed at {step}: half is said", True, said if state == "mixed" else step in ("bringing", "importing") or not said) if state != "then" else None
                again = back(A, good["id"], how="exact", databases=[name])
                is_("once more and all is right", ("done", was, "1"), (again["status"], sums(A), sql(f"select id from {name}.t")))


def far():
    """S3 whose line is cut in the middle, and that comes back."""
    word = secrets.token_hex(12)
    far_start(word)
    try:
        far_id, _ = place("far", kind="s3", config={"address": "http://bakfar:9000/box/cut", "region": "", "key": "testkey", "secret": word, "in_path": True, "own_network": True})
        A = new("far")
        fill(A, 600)
        cut = lambda: docker("network", "disconnect", f"{BENCH}_default", FAR)
        join = lambda: docker("network", "connect", "--alias", "bakfar", f"{BENCH}_default", FAR)
        began = time.time()
        hit, run = watch(ask("admin", "POST", url(A), {})[1]["run"]["id"], "saving", lambda: (time.sleep(1), cut(), time.sleep(20), join()), 900)
        print(f"  line cut for 20 seconds: {run['status']} {run['code'] or ''} after {round(time.time() - began)} s")
        is_("the line came back", "done", run["status"])
        cut()
        began = time.time()
        run, _ = backup(A, 1500)
        print(f"  no line at all: {run['status']} {run['code']} after {round(time.time() - began)} s")
        is_("no line", ("failed", 1), (run["status"], page(A)["care"]["failures"]))
        join(), time.sleep(2)
        run, row = backup(A)
        is_("and good again", ("done", 0), (run["status"], page(A)["care"]["failures"]))
        was = sums(A)
        sh(NODE, f"rm '{DATA}/{A}'/big*")
        hit, run = watch(ask("admin", "POST", url(A, f"/{row['id']}/restore"), {"paths": [], "how": "over", "stop": True, "start": False, "safety": False, "databases": [], "second": False, "server": None})[1]["run"]["id"], "bringing", lambda: (cut(), time.sleep(15), join()), 900)
        print(f"  line cut while bringing back: {run['status']} {run['code'] or ''} {run['data'].get('remarks')}")
        if run["status"] == "done":
            is_("all of it came", was, sums(A))
        else:
            is_("half is said", True, "half" in run["data"].get("remarks", []))
        # A storage that was emptied or whose disk is away is not started anew.
        # Started anew each time: this S3 server remembers its folders for some minutes.
        docker("exec", FAR, "sh", "-c", "mv /srv/s3/box/cut /srv/s3/box/aside"), docker("restart", "-t", "1", FAR), time.sleep(4)
        run, _ = backup(A, 600)
        is_("a storage that is suddenly empty", ("failed", "store_empty"), (run["status"], run["code"]))
        docker("exec", FAR, "sh", "-c", "rm -rf /srv/s3/box/cut; mv /srv/s3/box/aside /srv/s3/box/cut"), docker("restart", "-t", "1", FAR), time.sleep(4)
        is_("and there again", "done", backup(A, 600)[0]["status"])
    finally:
        far_stop()
        do("sql", "update bakplus_places set sort = if(id = ?, -1, 5)", [places[0]])


def full():
    """The disk of a storage is full in the middle. The node runs once more with a small disk below its backups."""
    small = f"{STORES}/loss-small-{N}-node-1"
    A = new("full")
    image = docker("inspect", NODE, "--format", "{{.Config.Image}}")
    binds = [part for one in json.loads(docker("inspect", NODE, "--format", "{{json .HostConfig.Binds}}")) for part in ("-v", one)]
    docker("stop", "-t", "2", NODE), docker("rename", NODE, f"{NODE}-aside")
    try:
        docker("run", "-d", "--name", NODE, "--network", f"container:{PANEL}", "--user", "988:988", "--cap-drop", "ALL", "--read-only", "--tmpfs", "/tmp", "--tmpfs", f"{small}:size=120m,uid=988,gid=988,mode=700", *binds, image)
        time.sleep(3)
        place("small")
        fill(A, 60)
        run, row = backup(A)
        is_("fits", ("done", False), (run["status"], row["incomplete"]))
        was = sums(A)
        fill(A, 200)
        run, _ = backup(A, 900)
        print(f"  the disk of the storage is full: {run['status']} {run['code']} {run['detail']}")
        is_("does not fit", ("failed", "store_full"), (run["status"], run["code"]))
        is_("the one before is still there and good", [row["id"]], [one["id"] for one in page(A)["backups"]])
        run = back(A, row["id"], how="exact", safety=False)
        is_("and comes back", ("done", was), (run["status"], sums(A)))
    finally:
        docker("rm", "-f", NODE), docker("rename", f"{NODE}-aside", NODE), docker("start", NODE)
        time.sleep(2)
        do("sql", "update bakplus_places set sort = if(id = ?, -1, 5)", [places[0]])


def suspended():
    A = new("suspended")
    do("put", A, "/a.txt", "one")
    _, row = backup(A)
    do("sql", "update servers set status = 'suspended' where uuid = ?", [A])
    is_("nobody gets in", True, ask("admin", "POST", url(A), {})[0] in (403, 409) or wait(do("sql", "select max(id) id from bakplus_runs where uuid = ?", [A])[0]["id"])["code"] == "suspended")
    do("sql", "update bakplus_cares set plan = ?, next_at = date_sub(utc_timestamp(), interval 1 minute) where uuid = ?", [json.dumps({"kind": "daily", "at": "04:00", "zone": "UTC"}), A])
    tick()
    care = do("sql", "select next_at > utc_timestamp() later, failures from bakplus_cares where uuid = ?", [A])[0]
    is_("the plan pauses without a failure", (1, 0), (care["later"], care["failures"]))
    do("sql", "update servers set status = null where uuid = ?", [A])
    is_("its backups are still there", [row["id"]], [one["id"] for one in page(A)["backups"]])


def stopping():
    A = new("stopping")
    fill(A, 1200)
    before = page(A)["count"]
    run = ask("admin", "POST", url(A), {})[1]["run"]["id"]
    hit, ended = watch(run, "saving", lambda: ask("admin", "POST", url(A, f"/runs/{run}/stop")))
    is_("a big one stops", ("stopped", before), (ended["status"], page(A)["count"]))
    is_("and is no failure", 0, page(A)["care"]["failures"])


play([("kills", kills), ("a line that is cut", far), ("a full disk", full), ("suspended", suspended), ("stopping", stopping)])
