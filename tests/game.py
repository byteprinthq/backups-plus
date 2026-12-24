"""A pretended game that saves like Minecraft: it writes its world all the time, unless it was told save-off."""
import json, os, sys, threading, time
from pathlib import Path

home = Path("/home/container")
world = home / "world"
world.mkdir(exist_ok=True)
saving = True
lock = threading.Lock()
log = (home / "heard.txt").open("a", buffering=1)


def write(count):
    # Two files that only fit together when nobody reads in between.
    for half in ("left", "right"):
        (world / f"{half}.json").write_text(json.dumps({"count": count}))
        time.sleep(0.02)


def play():
    count = 0
    while True:
        with lock:
            if saving:
                count += 1
                write(count)
        time.sleep(0.02)


threading.Thread(target=play, daemon=True).start()
print("Done (0.1s)! For help, type \"help\"", flush=True)
for line in sys.stdin:
    word = line.strip()
    log.write(f"{time.time():.2f} {word}\n")
    if word == "stop":
        break
    if word in ("save-off", "save-on"):
        with lock:
            saving = word == "save-on"
        print("Automatic saving is now " + ("enabled" if saving else "disabled"), flush=True)
    elif word.startswith("save-all") and not (home / "mute").exists():
        print("Saved the game", flush=True)
os._exit(0)
