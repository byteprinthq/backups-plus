"""What the tests share: the line into the panel (ask.php), counting, and the files of a server as the node has them."""
import hashlib, hmac, json, os, re, subprocess, sys, time

# No default: these tests make and delete servers, storages and rows, so the panel has to be named every time.
BENCH = os.environ["BENCH"]
PANEL = f"{BENCH}-panel-1"
NODE = os.environ["NODE_PROGRAM"]
# Wings has no shell; the program on the node sees the same folders, as the same user.
WINGS = NODE
sys.stdout.reconfigure(encoding="utf8", line_buffering=True)
HERE = os.path.dirname(os.path.abspath(__file__))
env = {**os.environ, "MSYS_NO_PATHCONV": "1"}
subprocess.run(["docker", "cp", f"{HERE}/ask.php", f"{PANEL}:/tmp/bakplus-ask.php"], check=True, env=env, capture_output=True)
line = subprocess.Popen(["docker", "exec", "-i", PANEL, "php", "/tmp/bakplus-ask.php"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, env=env, encoding="utf8")
# An image that runs what the server says, so that the game of these tests can be one of its files.
if not subprocess.run(["docker", "images", "-q", "byteprint-bakplus-game:1"], env=env, capture_output=True).stdout:
    subprocess.run(["docker", "build", "-q", "-t", "byteprint-bakplus-game:1", "-"], input=b'FROM byteprint-game:1\nCMD ["sh", "-c", "exec $STARTUP"]\n', env=env, check=True, capture_output=True)
wrong = asked = 0


def do(what, *args):
    line.stdin.write(json.dumps([what, list(args)]) + "\n")
    line.stdin.flush()
    while True:
        got = line.stdout.readline()
        if got == "":
            sys.exit("the line into the panel broke")
        if got.startswith("\x01"):
            got = json.loads(got[1:])
            if "trouble" in got:
                raise RuntimeError(got["trouble"])
            return got["ok"]
        print("  panel:", got.rstrip()[:300])


def server(name, owner="admin"):
    for _ in range(5):
        try:
            return make(name, owner)
        except RuntimeError as trouble:
            # Somebody else took the same port at the same moment.
            if "Unique" not in str(trouble):
                raise
            time.sleep(1)
    raise RuntimeError("no free port")


def make(name, owner):
    ports = subprocess.run(["docker", "ps", "--format", "{{.Ports}}"], env=env, capture_output=True, encoding="utf8").stdout
    return do("server", name, owner, sorted({int(port) for port in re.findall(r":(\d+)->", ports)}))


def ask(who, method, path, body=None):
    status, answer = do("ask", who, method, path, body or {})
    if status >= 500 and status != 503:
        print(f"  {status} {method} {path}: {json.dumps(answer)[:400]}")
    # The owner's questions to a storage go through the queue; the answer is what comes of it.
    if status == 202 and isinstance(answer, dict) and "trial" in answer:
        for _ in range(2000):
            _, now = do("ask", who, "GET", f"/api/admin/extensions/backups-plus/trials/{answer['trial']}", {})
            if now["done"]:
                return now["status"], now["body"]
            time.sleep(0.5)
        raise RuntimeError("the storage was never asked to the end")
    return status, answer


def is_(what, want, got):
    global wrong, asked
    asked += 1
    if want != got:
        wrong += 1
        if isinstance(want, list) and isinstance(got, list) and len(want) + len(got) > 8:
            # Long lists: only what differs.
            print(f"WRONG {what}: missing {str([row for row in want if row not in got])[:600]}, too much {str([row for row in got if row not in want])[:600]}, of {len(want)}")
        else:
            print(f"WRONG {what}: wanted {str(want)[:300]}, got {str(got)[:300]}")
    return want == got


def end():
    print(f"{asked} right" if not wrong else f"{wrong} of {asked} wrong")
    sys.exit(1 if wrong else 0)


def key_of(key, number=1):
    """The key of one node's part, made from the key of the storage as the README says."""
    return hmac.new(key.encode(), f"node-{number}".encode(), hashlib.sha256).hexdigest()


def sh(where, script):
    out = subprocess.run(["docker", "exec", "-i", where, "sh"], input=script.encode(), env=env, capture_output=True)
    if out.returncode:
        raise RuntimeError(out.stderr.decode()[:600])
    return out.stdout.decode()


def folder(uuid):
    return f"/var/lib/{BENCH}/data/{uuid}"


def sums(uuid, below="", leave="", at=""):
    """Every file with its checksum, every link with its target, every folder; and rights and times."""
    text = sh(WINGS, f"cd '{at or folder(uuid)}/{below}' && find . -type f {leave} -exec sha256sum {{}} + | sort -k2; find . -type l {leave} -exec sh -c 'echo \"$1 > $(readlink \"$1\")\"' _ {{}} \\; | sort; find . -mindepth 1 {leave} -exec stat -c '%a %n' {{}} + | sort -k2; find . -type f {leave} -exec stat -c '%Y %n' {{}} + | sort -k2")
    # The extension Scanner puts a file of its own there for a moment.
    return [row for row in text.splitlines() if not re.search(r" (\./)?\.scanner-check-\d+-[0-9a-f]+$", row)]


def wait(run, seconds=240):
    until = time.time() + seconds
    while time.time() < until:
        got = do("run", run)
        if got["status"] not in ("waiting", "running"):
            return got
        time.sleep(1)
    raise RuntimeError(f"run {run} does not end: {got}")


def ready(uuid):
    for _ in range(90):
        if do("status", uuid) is None:
            break
        time.sleep(1)
    else:
        raise RuntimeError("not installed")
    # The folder belongs to root until the first start.
    do("power", uuid, "start")
    for _ in range(60):
        if sh(NODE, f"stat -c %u '{folder(uuid)}'").strip() != "0":
            break
        time.sleep(1)
    # A kill while it is still starting looks like a crash to Wings, which starts it once more: off counts only when it stays off.
    calm = 0
    for _ in range(90):
        if do("state", uuid) == "offline":
            calm += 1
            if calm == 8:
                return
        else:
            calm = 0
            do("power", uuid, "kill")
        time.sleep(1)
    raise RuntimeError("does not stay off")


def far_image():
    """An image of our own of the machine outside (SFTP, S3): that of the extension Node goes away with its tests."""
    if not subprocess.run(["docker", "images", "-q", "byteprint-bakplus-far:1"], env=env, capture_output=True).stdout:
        subprocess.run(["docker", "build", "-q", "-t", "byteprint-bakplus-far:1", "-f", "far.Dockerfile", "."], cwd=f"{HERE}/../../node/tests", env=env, check=True, capture_output=True)
    return "byteprint-bakplus-far:1"


FAR, SLOW = f"{BENCH}-bakplus-far", f"{BENCH}-bakplus-slow"


far_mine = False


def far_start(word, sftp=True):
    """The machine outside of this panel, as `bakfar` in its network. It ends by itself after two hours, should nobody take it away."""
    global far_mine
    look = subprocess.run(["docker", "ps", "-a", "--filter", f"name=^{FAR}$", "--format", "{{.State}}"], env=env, capture_output=True, encoding="utf8", check=True).stdout.strip()
    if look == "running":
        sys.exit(f"{FAR} runs already: another run of these tests is using it. If not: docker rm -f {FAR}")
    far_mine = True
    far_stop()
    more = 'echo "somebody:$WORD" | chpasswd 2>/dev/null; mkdir -p /home/somebody/saved; chown -R somebody:somebody /home/somebody; /usr/sbin/sshd; ' if sftp else ""
    subprocess.run(["docker", "run", "-d", "--name", FAR, "--network", f"{BENCH}_default", "--network-alias", "bakfar", "-e", f"WORD={word}", far_image(), "sh", "-c",
        more + 'mkdir -p /srv/s3/box; exec timeout 7200 rclone serve s3 /srv/s3 --addr :9000 --auth-key "testkey,$WORD"'], env=env, capture_output=True, encoding="utf8", check=True)
    # Not a guess how long it takes: it answers.
    for _ in range(60):
        if subprocess.run(["docker", "exec", FAR, "sh", "-c", "wget -q -O /dev/null http://127.0.0.1:9000/ 2>&1 | grep -q 403 || nc -z 127.0.0.1 9000"], env=env, capture_output=True).returncode == 0:
            return
        time.sleep(1)
    raise RuntimeError("the machine outside does not start")


def slow_start():
    """`bakslow`: ways to the machine outside that are late, see slow.js. After far_start()."""
    run = lambda *args: subprocess.run(["docker", *args], env=env, capture_output=True, check=args[0] != "rm")
    run("rm", "-f", SLOW)
    run("create", "--name", SLOW, "--network", f"{BENCH}_default", "--network-alias", "bakslow", "node:22-alpine", "node", "/slow.js")
    run("cp", f"{HERE}/slow.js", f"{SLOW}:/slow.js")
    run("start", SLOW)
    time.sleep(3)


def far_stop():
    if not far_mine:
        return
    subprocess.run(["docker", "rm", "-f", FAR, SLOW], env=env, capture_output=True)


def until(what, want, seconds=40):
    for _ in range(seconds * 2):
        if what() == want:
            return True
        time.sleep(0.5)
    return False
