"""A new SFTP machine always tells its key, so that a person can confirm it: 25 times in a row. python tests/confirm.py"""
import secrets
from stage import *

word = secrets.token_hex(12)
SFTP = {"host": "bakfar", "port": 22, "user": "somebody", "password": word, "folder": "saved/confirm"}


def always():
    said = []
    for _ in range(25):
        status, got = ask("admin", "POST", f"{ADMIN}/places", {"name": f"Loss confirm {N}", "kind": "sftp", "active": True, "nodes": [], "eggs": [], "second_id": None, "encryption": None, "config": SFTP})
        said.append((status, got.get("code"), str((got.get("more") or {})["host_key"] if got.get("more") else "")[:7]))
    is_("the key every time", [(422, "host_unknown", "SHA256:")] * 25, said)


far_start(word)
try:
    play([("a new machine", always)])
finally:
    far_stop()
