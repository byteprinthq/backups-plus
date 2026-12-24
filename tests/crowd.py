"""Many files in one folder, through the real queue with its 128 MB: the panel's own list would end the queue of the whole panel. python tests/crowd.py"""
from stage import *

worker = lambda: subprocess.run(["docker", "exec", PANEL, "pgrep", "-f", "artisan queue:work"], env=env, capture_output=True, encoding="utf8").stdout.split()
files = lambda uuid, work: do("php", f"$files = new \\Backups\\Files(\\Pterodactyl\\Models\\Server::query()->where('uuid', '{uuid}')->first()); {work}")


def many(uuid, count):
    sh(NODE, f"cd '{folder(uuid)}'; seq {count} | sed 's/.*/player-&.dat/' | xargs -n 2000 touch; echo 'cache/' > .pteroignore; mkdir -p cache; echo x > cache/x; echo one > 'it\"s, [odd] {{\\ }}.txt'")
    is_(f"{count} files are really there", count, int(sh(NODE, f"cd '{folder(uuid)}'; ls | grep -c '^player-'")))


def queue():
    is_("the queue has 128 MB", "128M", subprocess.run(["docker", "exec", PANEL, "php", "-r", "echo ini_get('memory_limit');"], env=env, capture_output=True, encoding="utf8").stdout)
    A = new("crowd")
    many(A, 20000)
    name = database(A, "crowd")
    sql(f"create table {name}.t (id int); insert into {name}.t values (7)")
    was, before = worker(), sums(A)
    run, row = backup(A)
    is_("20,000 files and a database", ("done", [name], None), (run["status"], (row or {}).get("databases"), (row or {}).get("lacks")))
    listed = [one["name"] for one in ask("admin", "GET", url(A, f"/{row['id']}/files"), {"folder": ""})[1]["items"]]
    is_("the server's own list counts", False, "cache" in listed)
    sql(f"update {name}.t set id = 8")
    sh(NODE, f"cd '{folder(A)}'; echo changed > player-7.dat; echo new > later.txt; rm -r cache")
    again = back(A, row["id"], how="exact", safety=True, databases=[name])
    is_("exactly as it was", ("done", None), (again["status"], again["code"]))
    is_("the files", [], sorted(set(line for line in before if "cache" not in line) - set(sums(A)))[:5])
    is_("the database", "7", sql(f"select id from {name}.t"))
    is_("nothing of ours is left", "", sh(NODE, f"ls -d '{folder(A)}/.backups-plus' 2>/dev/null || true").strip())
    is_("the queue is still the same one", was, worker())


def too_many():
    B = new("too-many")
    many(B, 200000)
    is_("more than can be looked through is said", "folder_full", files(B, "try { $files->stat('.nothing'); return 'fine'; } catch (\\Backups\\Refusal $refusal) { return $refusal->reason; }"))
    is_("the list of what stays out is read all the same", "cache/", (files(B, "return $files->ignored();") or "").strip())
    sh(NODE, f"mkdir -p '{folder(B)}/.backups-plus/databases'; echo x > '{folder(B)}/.backups-plus/databases/x'")
    is_("and ours is taken away", True, files(B, "return $files->tidy('.backups-plus/databases');"))
    is_("really", "", sh(NODE, f"ls -d '{folder(B)}/.backups-plus' 2>/dev/null || true").strip())
    is_("nothing Scanner left is known then", [], files(B, "return $files->passing();"))


def names():
    C = new("names")
    odd = ['quo"te.txt', "back\\slash", "{brace}", "[list],{\"name\":\"x\"}", "عربي ملف", "a" * 200, ".scanner-check-96-0123abcd", ".scanner-check-96-0123abcd.txt"]
    for one in odd:
        do("put", C, "/" + one, "12345") if "\\" not in one else sh(NODE, f"printf 12345 > '{folder(C)}/{one}'")
    is_("every name is read", {one: 5 for one in odd}, {one: (files(C, f"return $files->stat(json_decode({json.dumps(json.dumps(one)).replace('$', chr(92) + '$')}));") or {}).get("size") for one in odd})
    is_("only the exact name of Scanner", [".scanner-check-96-0123abcd"], files(C, "return $files->passing();"))
    is_("nothing where nothing is", None, files(C, "return $files->stat('.nothing/deeper/x');"))


play([("the queue", queue), ("too many", too_many), ("names", names)])
