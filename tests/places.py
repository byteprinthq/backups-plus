"""Storages outside the node, a second storage, databases, and what happens when things go wrong. Starts a small machine of its own with S3
and SFTP (the image of the extension Node's tests) and takes it away again. python tests/places.py, with --short without SFTP"""
import json, secrets, time
from kit import *

ADMIN = "/api/admin/extensions/backups-plus"
word = secrets.token_hex(12)
A = host = None
places = []


def docker(*args):
    out = subprocess.run(["docker", *args], env=env, capture_output=True, encoding="utf8")
    return out.stdout.strip()


def url(rest=""):
    return f"/api/client/servers/{A}/extensions/backups-plus{rest}"


def place(name, kind, config, **more):
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Place {name}", "kind": kind, "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": config, **more})
    if status == 201:
        places.append(got["id"])
    return status, got


def first(id):
    do("sql", "update bakplus_places set sort = if(id = ?, 0, 5) where name like 'Place %'", [id])


def backup(want="done"):
    meant = do("sql", "select id from bakplus_places where name like 'Place %' and sort = 0")[0]["id"]
    status, got = ask("admin", "POST", url(), {"note": None})
    if status != 202:
        return got
    run = wait(got["run"]["id"], 420)
    is_("backup ends", want, run["status"])
    if run["status"] != want:
        print("  ", run["code"], run["detail"])
    if run["status"] == "done":
        is_("it lies where it should", meant, do("sql", "select place_id from bakplus_backups where id = ?", [run["data"]["saved"]])[0]["place_id"])
    return run


def back(saved, **wish):
    status, got = ask("admin", "POST", url(f"/{saved}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": False, "databases": [], "second": False, **wish})
    if not is_("restore is taken", 202, status):
        return got
    run = wait(got["run"]["id"])
    is_("restore ends", ("done", None), (run["status"], run["code"]))
    return run


try:
    for row in do("sql", "select uuid from servers where name like 'Place %'"):
        do("delete", row["uuid"])
    do("sql", "delete from bakplus_places where name like 'Place %'")
    far_start(word)
    A = server("Place A", "admin")
    ready(A)
    sh(WINGS, f"cd '{folder(A)}'; for i in $(seq 200); do echo $i > f$i.txt; done; dd if=/dev/urandom of=big bs=1M count=8 2>/dev/null")
    one = sums(A)

    if "--databases" in sys.argv:
        first(place("local", "local", {"folder": "place-db"})[1]["id"])
    else:
        s3 = {"address": "http://bakfar:9000/box/games", "region": "", "key": "testkey", "secret": word, "in_path": True, "own_network": True}
        status, got = place("s3", "s3", {**s3, "secret": "wrong"})
        print("  S3, wrong secret:", status, got.get("code"), got.get("message"))
        is_("a wrong secret is refused", 422, status)
        status, got = place("s3", "s3", s3)
        if not is_("S3", 201, status):
            print(got)
        s3_id, s3_key = got["id"], got["sheet"]["key"]
        first(s3_id)
        run = backup()
        sh(WINGS, f"cd '{folder(A)}'; rm f*.txt; echo x > big")
        back(run["data"]["saved"])
        is_("the same from S3", one, sums(A))
        is_("nothing readable at the storage", "", sh(FAR, "grep -rl 'big\\|f100.txt' /srv/s3 || true").strip())

        # Plain restic with the key and the sign-in alone.
        def plain(where, inside, more=""):
            set_ = f"export RESTIC_REPOSITORY='{where}' RESTIC_PASSWORD='{key_of(key)}' RESTIC_CACHE_DIR=/tmp/plain-cache {more}; R=/tmp/restic; [ -x $R ] || R=/usr/local/lib/byteprint-node/restic"
            one = json.loads(sh(inside, f"{set_}; $R snapshots --no-lock --json --host {A}"))[0]
            sh(inside, f"{set_}; $R restore --no-lock {one['id'][:8]} --target /tmp/plain")
            found = sh(inside, "cd /tmp/plain; find . -type f -exec sha256sum {} + | sort -k2; rm -rf /tmp/plain /tmp/plain-cache").splitlines()
            return found == [row for row in one_files if row]

        one_files = sh(NODE, f"cd '{folder(A)}'; find . -type f -exec sha256sum {{}} + | sort -k2").splitlines()
        key = s3_key
        is_("plain restic from S3", True, plain("s3:http://bakfar:9000/box/games/node-1", NODE, f"AWS_ACCESS_KEY_ID=testkey AWS_SECRET_ACCESS_KEY={word}"))

        if "--short" not in sys.argv:
            sftp = {"host": "bakfar", "port": 22, "user": "somebody", "password": word, "folder": "saved"}
            status, got = place("sftp", "sftp", sftp)
            is_("an unknown machine is asked about", (422, "host_unknown"), (status, got.get("code")))
            print("  SFTP, first time:", got.get("message"), got.get("more"))
            seen = (got.get("more") or {}).get("host_key", "")
            status, got = place("sftp", "sftp", {**sftp, "password": "wrong", "host_key": seen})
            print("  SFTP, wrong password:", status, got.get("code"), got.get("message"))
            is_("a wrong password is refused", 422, status)
            status, got = place("sftp", "sftp", {**sftp, "host_key": seen})
            if not is_("SFTP", 201, status):
                print(got)
            sftp_id, key = got["id"], got["sheet"]["key"]
            first(sftp_id)
            run = backup()
            sh(WINGS, f"cd '{folder(A)}'; rm f*.txt")
            back(run["data"]["saved"])
            is_("the same from SFTP", one, sums(A))
            # On the machine it lies on, without signing in.
            tool = subprocess.run(["docker", "exec", NODE, "cat", "/usr/local/lib/byteprint-node/restic"], env=env, check=True, capture_output=True).stdout
            subprocess.run(["docker", "exec", "-i", FAR, "sh", "-c", "cat > /tmp/restic; chmod +x /tmp/restic"], input=tool, env=env, check=True)
            is_("plain restic where the SFTP storage lies", True, plain("/home/somebody/saved/node-1", FAR))

            # The address changes: the secret does not travel to a new machine by itself.
            status, got = ask("admin", "PATCH", f"{ADMIN}/places/{sftp_id}", {"name": "Place sftp", "kind": "sftp", "active": True, "nodes": [], "eggs": [], "second_id": None, "config": {"host": "elsewhere", "port": 22, "user": "somebody", "folder": "saved", "password": ""}})
            is_("another machine", True, status == 422 and got.get("code") in ("secret_again", "place_used"))

        # A second storage, and the first one is lost.
        status, got = place("first", "local", {"folder": "place-first"}, second_id=s3_id)
        is_("with a second storage", 201, status)
        first(got["id"])
        run = backup()
        saved = run["data"]["saved"]
        row = [one for one in ask("admin", "GET", url())[1]["backups"] if one["id"] == saved][0]
        is_("both have it", (True, None), (row["second"]["there"], row["second"]["message"]))
        is_("the copies are checked too", 202, ask("admin", "POST", f"{ADMIN}/places/{s3_id}/check")[0])
        is_("checked", True, until(lambda: do("sql", "select count(*) n from bakplus_runs where kind = 'check' and status in ('waiting','running')")[0]["n"], 0, 200))
        at = do("sql", "select checked_at, check_code, tried_at, try_code from bakplus_parts where place_id = ?", [s3_id])[0]
        is_("readable and tried", (True, None, True, None), (at["checked_at"] is not None, at["check_code"], at["tried_at"] is not None, at["try_code"]))
        sh(NODE, "cd /var/lib/byteprint-node/backups; mv place-first-node-1 place-aside")
        status, got = ask("admin", "GET", url(f"/{saved}/files"), {"folder": ""})
        is_("looks at the second one", (200, True), (status, got.get("second")))
        sh(WINGS, f"cd '{folder(A)}'; rm f*.txt")
        back(saved, second=True)
        is_("the same from the second one", one, sums(A))
        sh(NODE, "cd /var/lib/byteprint-node/backups; rm -rf place-first-node-1; mv place-aside place-first-node-1")
        # The second one does not answer: the first is good all the same, and it is said.
        docker("stop", "-t", "1", FAR)
        run = backup()
        row = [one for one in ask("admin", "GET", url())[1]["backups"] if one["id"] == run["data"].get("saved")][0]
        is_("good without the second", (False, True), (row["second"]["there"], bool(row["second"]["message"])))
        print("  second silent:", row["second"]["message"])
        # Nothing at all answers.
        first(s3_id)
        run = backup("failed")
        print("  first silent:", run["code"], run["tries"], "more tries")
        care = ask("admin", "GET", url())[1]["care"]
        is_("counted", 1, care["failures"])
        backup("failed")
        is_("mail after the second failure", True, until(lambda: do("sql", "select mailed_at from bakplus_cares where uuid = ?", [A])[0]["mailed_at"] is not None, True, 20))
        docker("start", FAR)
        time.sleep(4)
        backup()
        is_("good again", 0, ask("admin", "GET", url())[1]["care"]["failures"])

    # Databases.
    secret = docker("exec", f"{BENCH}-database-1", "printenv", "MARIADB_ROOT_PASSWORD")
    host = do("php", f"return \\Pterodactyl\\Models\\DatabaseHost::query()->forceCreate(['name' => 'Place test', 'host' => 'database', 'port' => 3306, 'username' => 'root', 'password' => encrypt('{secret}'), 'max_databases' => null])->id;")
    status, got = ask("admin", "POST", f"/api/client/servers/{A}/databases", {"database": "shop", "remote": "%"})
    is_("a database", 200, status)
    name = do("sql", "select d.`database` from `databases` d join servers s on s.id = d.server_id where s.uuid = ? order by d.id desc limit 1", [A])[0]["database"]

    def query(sql):
        return do("php", f"config(['database.connections.bak' => ['driver' => 'mariadb', 'host' => 'database', 'port' => 3306, 'database' => '{name}', 'username' => 'root', 'password' => '{secret}', 'charset' => 'utf8mb4']]); return \\DB::connection('bak')->{sql};")

    query("unprepared(\"create table items (id int primary key, name text, picture blob); insert into items values (1, 'DEFINER=`a`@`b` سيف', 0x00FF1A0A), (2, 'it\\\\'s; -- x', null); create view names as select name from items; create trigger low before insert on items for each row set new.name = lower(new.name)\")")
    was = query("select('select id, name, hex(picture) p from items order by id')")
    run = backup()
    saved = run["data"]["saved"]
    row = [one for one in ask("admin", "GET", url())[1]["backups"] if one["id"] == saved][0]
    is_("the database is in it", ([name], []), (row["databases"], row["remarks"]))
    is_("no dump is left behind", "", sh(WINGS, f"ls -d '{folder(A)}/.backups-plus' 2>/dev/null || true").strip())
    query("unprepared('delete from items; drop view names; insert into items values (9, 0, null)')")
    run = back(saved, databases=[name])
    is_("no remarks", [], run["data"].get("remarks", []))
    is_("the same rows", was, query("select('select id, name, hex(picture) p from items order by id')"))
    is_("the view is back", 2, len(query("select('select * from names')")))
    # Somebody writes commands of their own into the file: it never gets there, the sum is compared first.
    is_("the folder is closed", 403, ask("admin", "GET", f"/api/client/servers/{A}/files/contents", {"file": f"/.backups-plus/databases/{name}.sql"})[0])
    is_("the folder is closed for writing", 403, ask("admin", "POST", f"/api/client/servers/{A}/files/create-folder", {"root": "/", "name": ".backups-plus"})[0])
finally:
    if A:
        do("delete", A)
        do("sql", "delete from bakplus_runs where uuid = ?", [A])
        do("sql", "delete from bakplus_backups where uuid = ? or host = ?", [A, A])
        do("sql", "delete from bakplus_space where host = ?", [A])
        do("sql", "delete from bakplus_cares where uuid = ?", [A])
    if host:
        do("sql", "delete from database_hosts where id = ?", [host])
    for id in places:
        do("sql", "delete from bakplus_places where id = ?", [id])
    sh(NODE, "rm -rf /var/lib/byteprint-node/backups/place-*")
    far_stop()
end()
