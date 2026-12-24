"""The first storage fails in every way we can make happen: a look into a backup goes to the second one, without a question. python tests/second.py"""
import secrets
from stage import *

word = secrets.token_hex(12)
GOOD = {"address": "http://bakfar:9000/box/second", "region": "", "key": "testkey", "secret": word, "in_path": True, "own_network": True}
SFTP = {"host": "bakfar", "port": 22, "user": "somebody", "password": word, "folder": "saved/second"}


def bend(id, change):
    do("php", f"$place = \\Backups\\Place::query()->find({id}); $place->config = array_merge($place->config, json_decode({json.dumps(json.dumps(change))}, true)); $place->save();")


def said(id):
    """What the program itself says about this storage, so that each case is really the one it is meant to be."""
    return do("php", f"$one = \\Backups\\Saved::query()->find({id}); ['part' => $part, 'snapshot' => $snapshot] = $one->source(null); try {{ $part->program($one->host, \\Pterodactyl\\Models\\Server::query()->where('uuid', $one->uuid)->first())->backupFiles($part->address(), $snapshot, '', null, 50); return 'fine'; }} catch (\\Node\\Trouble $trouble) {{ return $trouble->reason; }}")


def each(name, good, ways):
    second, _ = place(f"{name}-second")
    first, _ = place(f"{name}-first", kind=name, config=good, second_id=second)
    A = new(name)
    sh(NODE, f"echo hello > '{folder(A)}/a.txt'")
    run, row = backup(A)
    is_(f"{name}: both have it", ("done", True), (run["status"], page(A)["backups"][0]["second"]["there"]))
    look = lambda: ask("admin", "GET", url(A, f"/{row['id']}/files"), {"folder": ""})
    status, got = look()
    is_(f"{name}: the first one answers", (200, False), (status, got.get("second")))
    for reason, change in ways:
        bend(first, change)
        is_(f"{name}, {reason}: it is that", reason, said(row["id"]))
        began = time.time()
        status, got = look()
        is_(f"{name}, {reason}: the second one takes over", (200, True, True), (status, got.get("second"), "a.txt" in [one["name"] for one in got.get("items", [])]))
        print(f"  {name}, {reason}: after {time.time() - began:.0f} s")
        bend(first, good)
    status, got = look()
    is_(f"{name}: and the first one again", (200, False), (status, got.get("second")))


def s3():
    each("s3", GOOD, [("store_keys", {"secret": "wrong"}), ("no_connection", {"address": "http://bakfar:9999/box/second"}), ("address_unknown", {"address": "http://nobody-here:9000/box/second"}),
        ("too_slow", {"address": "http://bakslow:9100/box/second"}), ("no_store", {"address": "http://bakfar:9000/box/empty"})])


def sftp():
    status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Loss key {N}", "kind": "sftp", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": SFTP})
    key = got["more"]["host_key"]
    good = {**SFTP, "host_key": key}
    each("sftp", good, [("sign_in", {"password": "wrong"}), ("host_changed", {"host_key": "SHA256:" + "A" * 43}), ("no_connection", {"port": 23}), ("address_unknown", {"host": "nobody-here"})])


far_start(word)
slow_start()
try:
    play([("S3", s3), ("SFTP", sftp)])
finally:
    far_stop()
