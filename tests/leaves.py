"""Switched off or removed while things run: nothing of ours is left behind, and nothing half done. Needs byp: BYP=<path> python tests/leaves.py"""
import secrets
from stage import *

BYP = os.environ["BYP"]



def byp(*args):
    out = subprocess.run([BYP, *args], env=env, capture_output=True, encoding="utf8")
    return out.returncode, (out.stdout + out.stderr).strip()


def big(uuid, megabytes=600):
    sh(NODE, f"cd '{DATA}/{uuid}'; for i in $(seq {megabytes // 50}); do dd if=/dev/urandom of=big$i bs=1M count=50 2>/dev/null; done")


def off():
    A = new("off")
    name = database(A, "off")
    sql(f"create table {name}.t (id int); insert into {name}.t values (1)")
    big(A)
    run, row = backup(A)
    is_("a backup", "done", run["status"])
    # A download lies ready in the folder of the server, and a backup runs.
    pack = wait(ask("admin", "POST", url(A, f"/{row['id']}/pack"), {"path": "big1", "folder": False})[1]["run"]["id"])
    is_("a download is ready", "done", pack["status"])
    big(A)
    runs = ask("admin", "POST", url(A), {})[1]["run"]["id"]
    until(lambda: do("run", runs)["step"], "saving", 60)
    code, text = byp("off", "backups-plus", "--wait")
    print("  off:", code, text[-300:])
    is_("switched off", 0, code)
    is_("its folder in the server is gone", "", sh(NODE, f"ls -d '{DATA}/{A}/.backups-plus' 2>/dev/null || true").strip())
    is_("no dumps on the panel", "", sh(PANEL, "ls -A /app/storage/app/backups-plus 2>/dev/null || true").strip())
    is_("the run is ended", 0, do("sql", "select count(*) n from bakplus_runs where status in ('waiting','running')")[0]["n"])
    code, text = byp("on", "backups-plus", "--wait")
    is_("on again", 0, code)
    is_("the run says that it was stopped", True, do("run", runs)["status"] in ("stopped", "failed"))
    is_("and the backup of before is there", [row["id"]], [one["id"] for one in page(A)["backups"]])

    # In the middle of bringing back over the files of now it is refused.
    back_ = ask("admin", "POST", url(A, f"/{row['id']}/restore"), {"paths": [], "how": "exact", "stop": True, "start": False, "safety": False, "databases": [], "second": False, "server": None})[1]["run"]["id"]
    until(lambda: do("run", back_)["step"], "bringing", 60)
    code, text = byp("off", "backups-plus", "--wait")
    print("  off while bringing back:", code, text[-400:])
    is_("refused", True, code != 0)
    ended = wait(back_)
    is_("and it came to its end", ("done", None), (ended["status"], ended["code"]))


play([("switched off", off)])
