"""A right storage that is slow is taken, and one that does not answer is never called wrong. python tests/slow.py"""
import secrets, time
from kit import *

ADMIN = "/api/admin/extensions/backups-plus"
word = secrets.token_hex(12)


def place(at, secret=word):
    began = time.time()
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Slow {at}", "kind": "s3", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None,
        "config": {"address": f"http://{at}/box/{secrets.token_hex(4)}", "region": "", "key": "testkey", "secret": secret, "in_path": True, "own_network": True}})
    print(f"  {at}: {status} {got.get('code', '')} after {time.time() - began:.0f} s")
    return status, got


try:
    far_start(word, sftp=False)
    slow_start()
    is_("a quick one", 201, place("bakfar:9000")[0])
    for seconds in (1, 3):
        is_(f"right, but every word {seconds} s late", 201, place(f"bakslow:900{seconds}")[0])
    status, got = place("bakfar:9000", "wrong")
    is_("a wrong secret says so", (422, "store_keys"), (status, got.get("code")))
    for at in ("bakslow:9020", "bakslow:9100"):
        status, got = place(at)
        is_(f"{at}: too slow, and not that the keys are wrong", (422, "too_slow"), (status, got.get("code")))
    for at in ("bakfar:9999", "nobody-here:9000"):
        status, got = place(at)
        is_(f"{at}: nobody there", (422, True), (status, got.get("code") in ("no_connection", "address_unknown")))
finally:
    for row in do("sql", "select id from bakplus_places where name like 'Slow bak%' or name like 'Slow nobody%'"):
        ask("admin", "DELETE", f"{ADMIN}/places/{row['id']}")
    far_stop()
end()
