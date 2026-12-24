"""One archive of a whole server with very many files at its top: made within 128 MB, and without our folder. python tests/top.py"""
from stage import *


def fill(uuid, count):
    sh(NODE, f"cd '{folder(uuid)}'; seq {count} | sed 's/.*/player-&.dat/' | xargs -n 2000 touch; mkdir -p .backups-plus/databases world; echo secret > .backups-plus/databases/shop.sql; echo level > world/level.dat")
    is_(f"{count} files are really there", count, int(sh(NODE, f"cd '{folder(uuid)}'; ls | grep -c '^player-'")))


def whole():
    is_("the panel has 128 MB", "128M", do("php", "return ini_get('memory_limit');"))
    for way in (["."], [""]):
        A = new("top" + str(len(way[0])))
        fill(A, 20000)
        began = time.time()
        status, got = ask("admin", "POST", f"/api/client/servers/{A}/files/compress", {"root": "/", "files": way})
        print(f"  {way}: {status} after {time.time() - began:.0f} s")
        if way == [""] and status == 422:
            continue
        is_(f"{way}: an archive of everything", 200, status)
        names = sh(NODE, f"cd '{folder(A)}'; tar -tzf archive-*.tar.gz").splitlines()
        is_("all files in it", 20000, sum("player-" in one for one in names))
        is_("folders too", True, any(one.endswith("world/level.dat") for one in names))
        is_("ours is not", [], [one for one in names if ".backups-plus" in one])


def too_many():
    B = new("top-many")
    fill(B, 60000)
    status, got = ask("admin", "POST", f"/api/client/servers/{B}/files/compress", {"root": "/", "files": ["."]})
    is_("more than that is said, nothing is made", (409, True), (status, "too many files" in json.dumps(got)))
    is_("no archive", "0", sh(NODE, f"cd '{folder(B)}'; ls | grep -c '^archive' || true").strip())


play([("the whole server", whole), ("too many", too_many)])
