"""A stage for the harder tests: a storage, servers and databases with names of their own, and all of it taken away again."""
from kit import *

N = str(int(time.time()))
WHO = f"bak-loss-{N}"
ADMIN = "/api/admin/extensions/backups-plus"
DATA = f"/var/lib/{BENCH}/data"
STORES = "/var/lib/byteprint-node/backups"
servers, places, hosts = [], [], []
parts = {int(one) for one in sys.argv[1:] if one.isdigit()}
url = lambda uuid, rest="": f"/api/client/servers/{uuid}/extensions/backups-plus{rest}"
page = lambda uuid: ask("admin", "GET", url(uuid))[1]


def root(script):
    """As root of the machine: for files the program on the node may not read."""
    out = subprocess.run(["docker", "run", "--rm", "-i", "-v", f"{DATA}:{DATA}", "alpine:3", "sh"], input=script.encode(), env=env, capture_output=True)
    if out.returncode:
        raise RuntimeError(out.stderr.decode()[:400])
    return out.stdout.decode()


def place(name, **more):
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Loss {name} {N}", "kind": "local", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"folder": f"loss-{name}-{N}"}, **more})
    if status != 201:
        raise RuntimeError(got)
    places.append(got["id"])
    do("sql", "update bakplus_places set sort = if(id = ?, -1, 5)", [got["id"]])
    return got["id"], got["sheet"]["key"]


def new(name):
    uuid = server(f"Loss {name} {N}")
    servers.append(uuid)
    ready(uuid)
    return uuid


def backup(uuid, seconds=300):
    status, got = ask("admin", "POST", url(uuid), {})
    if status != 202:
        raise RuntimeError(got)
    run = wait(got["run"]["id"], seconds)
    row = next((one for one in page(uuid)["backups"] if one["id"] == run["data"].get("saved")), None)
    return run, row


def back(uuid, saved, **wish):
    status, got = ask("admin", "POST", url(uuid, f"/{saved}/restore"), {"paths": [], "how": "over", "stop": True, "start": False, "safety": True, "databases": [], "second": False, "server": None, **wish})
    return wait(got["run"]["id"]) if status == 202 else {"status": "refused", "code": got.get("code"), "data": {}, "id": None}


def database(uuid, name):
    if not hosts:
        secret = subprocess.run(["docker", "exec", f"{BENCH}-database-1", "printenv", "MARIADB_ROOT_PASSWORD"], env=env, capture_output=True, encoding="utf8").stdout.strip()
        hosts.append(do("php", f"return \\Pterodactyl\\Models\\DatabaseHost::query()->forceCreate(['name' => 'Loss {N}', 'host' => 'database', 'port' => 3306, 'username' => 'root', 'password' => encrypt('{secret}'), 'max_databases' => null])->id;"))
    is_("a database", 200, ask("admin", "POST", f"/api/client/servers/{uuid}/databases", {"database": name, "remote": "%"})[0])
    # The panel takes any of its hosts, so this asks for the newest one of the server.
    return do("sql", "select d.`database` from `databases` d join servers s on s.id = d.server_id where s.uuid = ? order by d.id desc limit 1", [uuid])[0]["database"]


def sql(text, wait_=True):
    how = subprocess.run if wait_ else subprocess.Popen
    more = {"capture_output": True, "encoding": "utf8"} if wait_ else {"stdout": subprocess.DEVNULL, "stderr": subprocess.DEVNULL}
    out = how(["docker", "exec", f"{BENCH}-database-1", "sh", "-c", 'mariadb -N -uroot -p"$MARIADB_ROOT_PASSWORD" -e "$0"', text], env=env, **more)
    if wait_ and out.returncode:
        raise RuntimeError(out.stderr)
    return out.stdout.strip() if wait_ else out


def tick():
    for lock in ("hour", "day"):
        do("php", f"\\Illuminate\\Support\\Facades\\Cache::forget('bakplus:{lock}'); return 1;")
    do("php", "return \\Illuminate\\Support\\Facades\\Artisan::call('backups-plus:tick', ['--all' => true]);")


def part(number, title, work):
    if parts and number not in parts:
        return
    print(f"{number}. {title}")
    try:
        work()
    except Exception as trouble:
        is_(f"{title} runs", "to its end", f"{type(trouble).__name__}: {trouble}")


def play(acts):
    try:
        do("sql", "update bakplus_places set sort = sort + 10")
        place("main")
        for number, (title, work) in enumerate(acts, 1):
            part(number, title, work)
    finally:
        do("away", WHO)
        for one in servers:
            do("delete", one)
            for table in ("backups", "runs", "cares"):
                do("sql", f"delete from bakplus_{table} where uuid = ?", [one])
        for one in places:
            ask("admin", "DELETE", f"{ADMIN}/places/{one}")
            do("sql", "delete from bakplus_places where id = ?", [one])
        for one in hosts:
            do("sql", "delete from `databases` where database_host_id = ?", [one])
            do("sql", "delete from database_hosts where id = ?", [one])
        sh(NODE, f"rm -rf {STORES}/loss-*-{N}*")
    end()
