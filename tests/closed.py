"""The folder the extension uses in a server is closed for the panel's file requests, under every name for it. python tests/closed.py"""
from kit import *

A = None
try:
    A = server("Closed A")
    ready(A)
    sh(NODE, f"cd '{folder(A)}'; mkdir -p .backups-plus/databases plain; echo secret > .backups-plus/databases/shop.sql; echo open > plain/a.txt")
    files = f"/api/client/servers/{A}/files"
    status, got = ask("admin", "GET", f"{files}/list", {"directory": "/"})
    names = [row["attributes"]["name"] for row in got["data"]]
    is_("not in the list", (True, False), ("plain" in names, ".backups-plus" in names))
    for path in ("/.backups-plus/databases/shop.sql", ".backups-plus/databases/shop.sql", "//.backups-plus//databases/shop.sql", "/plain/../.backups-plus/databases/shop.sql", "/./.backups-plus/databases/shop.sql"):
        is_(f"read {path}", 403, ask("admin", "GET", f"{files}/contents", {"file": path})[0])
        is_(f"download {path}", 403, ask("admin", "GET", f"{files}/download", {"file": path})[0])
    is_("list", 403, ask("admin", "GET", f"{files}/list", {"directory": "/.backups-plus/databases"})[0])
    is_("rename out", 403, ask("admin", "PUT", f"{files}/rename", {"root": "/", "files": [{"from": ".backups-plus/databases/shop.sql", "to": "plain/shop.sql"}]})[0])
    is_("rename the folder", 403, ask("admin", "PUT", f"{files}/rename", {"root": "/", "files": [{"from": ".backups-plus", "to": "mine"}]})[0])
    is_("copy", 403, ask("admin", "POST", f"{files}/copy", {"location": "/.backups-plus/databases/shop.sql"})[0])
    is_("delete", 403, ask("admin", "POST", f"{files}/delete", {"root": "/", "files": [".backups-plus"]})[0])
    is_("delete inside", 403, ask("admin", "POST", f"{files}/delete", {"root": "/.backups-plus", "files": ["databases"]})[0])
    is_("write", 403, ask("admin", "POST", f"{files}/write?file=/.backups-plus/databases/shop.sql", {})[0])
    is_("compress it", 403, ask("admin", "POST", f"{files}/compress", {"root": "/", "files": [".backups-plus"]})[0])
    is_("compress inside", 403, ask("admin", "POST", f"{files}/compress", {"root": "/.backups-plus", "files": ["databases"]})[0])
    is_("other files still work", 200, ask("admin", "GET", f"{files}/contents", {"file": "/plain/a.txt"})[0])
    is_("compress something else", 200, ask("admin", "POST", f"{files}/compress", {"root": "/", "files": ["plain"]})[0])
    is_("still there", "secret", sh(NODE, f"cat '{folder(A)}/.backups-plus/databases/shop.sql'").strip())
finally:
    if A:
        do("delete", A)
end()
