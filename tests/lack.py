"""A column or a table that an update did not make: the panel goes on, says it once in its log and in words on the page."""
from stage import *

LOG = "cat /app/storage/logs/laravel-*.log | grep -c 'production.ERROR.*bakplus_cares' || true"


def column():
    A = new("lack")
    count = lambda: int(sh(PANEL, LOG).strip())
    # Only our own notes: the queue of the panel lies beside its cache.
    clear = ("$r = \\Illuminate\\Support\\Facades\\Cache::getStore()->connection(); $p = strlen((string) config('database.redis.options.prefix'));"
             "foreach ($r->keys(\\Illuminate\\Support\\Facades\\Cache::getPrefix().'bakplus:lack:*') as $k) { $r->del(substr($k, $p)); } return 1;")
    do("php", clear)
    try:
        do("sql", "alter table bakplus_cares rename column rules_from to rules_from_away")
        first = count()
        for _ in range(3):
            do("php", "return \\Illuminate\\Support\\Facades\\Artisan::call('backups-plus:tick');")
        # One failure is two lines: the panel's list of extensions, and the error itself.
        is_("the log says it once", True, 0 < count() - first <= 2)
        do("sql", "alter table bakplus_cares rename to bakplus_cares_away")
        status, got = ask("admin", "GET", url(A))
        is_("the page says it in words", (503, "tables"), (status, got.get("code")))
        status, got = ask("admin", "GET", f"{ADMIN}/servers")
        is_("the admin page too", (503, "tables"), (status, got.get("code")))
        do("sql", "alter table bakplus_runs rename to bakplus_runs_away")
        is_("no tick is started", False, do("php", "return \\Backups\\TickCommand::waits();"))
        is_("a server still starts", 204, ask("admin", "POST", f"/api/client/servers/{A}/power", {"signal": "start"})[0])
        out = subprocess.run(["docker", "exec", "-u", "nginx", PANEL, "php", "artisan", "list"], env=env, capture_output=True, text=True, encoding="utf8").stdout
        is_("the extension is loaded", True, "backups-plus:tick" in out)
        B = server(f"Loss gone {N}")
        do("delete", B)
        is_("a server can be deleted", 0, do("sql", "select count(*) n from servers where uuid = ?", [B])[0]["n"])
    finally:
        for table in ("runs", "cares"):
            if do("sql", "select table_name from information_schema.tables where table_schema = database() and table_name = ?", [f"bakplus_{table}_away"]):
                do("sql", f"alter table bakplus_{table}_away rename to bakplus_{table}")
        if do("sql", "select column_name from information_schema.columns where table_schema = database() and table_name = 'bakplus_cares' and column_name = 'rules_from_away'"):
            do("sql", "alter table bakplus_cares rename column rules_from_away to rules_from")
    is_("whole again", 200, ask("admin", "GET", url(A))[0])
    ask("admin", "POST", f"{ADMIN}/places", {"name": f"Loss http {N}", "kind": "s3", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": {"address": "http://10.0.0.9/x", "key": "a", "secret": "b"}})
    is_("a refusal is no fault of the extension", 0, int(sh(PANEL, "cat /app/storage/logs/laravel-*.log | grep -c 'Failed to load .*Use an https address.*' || true").strip()) - refused)


refused = int(sh(PANEL, "cat /app/storage/logs/laravel-*.log | grep -c 'Failed to load .*Use an https address.*' || true").strip())
play([("a missing column and table", column)])
