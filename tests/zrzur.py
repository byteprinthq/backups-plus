"""What is handed to the extension Zrzur Bot, with a stand-in for it, and that the mails stay when it is not there or says no."""
from stage import *

STAND_IN = r"""
if (! class_exists('ZrzurBot\\Hand', false)) {
    eval('namespace ZrzurBot; final class Hand { public static array $got = []; public static bool $takes = true;
        public static function person($id, $user, $kind, $words, $url, $actions) { self::$got[] = ["person", $user->username, $kind, $words, $url]; return self::$takes; }
        public static function event($id, $kind, $server, $facts, $url) { self::$got[] = ["event", $server?->name, $kind, $facts, $url]; return true; } }');
}
$real = app(\Pterodactyl\Services\Extensions\ExtensionRepository::class);
app()->instance(\Pterodactyl\Services\Extensions\ExtensionRepository::class, new class { public function enabled() { return collect(['zrzurbot' => 1]); } });
\ZrzurBot\Hand::$got = []; \ZrzurBot\Hand::$takes = TAKES;
\Illuminate\Support\Facades\Notification::fake();
$server = \Pterodactyl\Models\Server::query()->where('uuid', 'UUID')->first(); $care = \Backups\Care::of($server);
try { WORK } finally { app()->instance(\Pterodactyl\Services\Extensions\ExtensionRepository::class, $real); }
return ['got' => \ZrzurBot\Hand::$got, 'mails' => collect(\Illuminate\Support\Facades\Notification::sentNotifications())->flatten(3)->count()];
"""


def told(uuid, work, takes=True):
    return do("php", STAND_IN.replace("UUID", uuid).replace("TAKES", "true" if takes else "false").replace("WORK", work))


def kinds():
    A = new("zrzur")
    fail = "$care->update(['failures' => 2, 'mailed_at' => null]); \\Backups\\Notice::aboutServer($care, $server, 'CODE');"
    for code, kind in (("store", "backup_failed"), ("incomplete", "backup_incomplete")):
        out = told(A, fail.replace("CODE", code))
        is_(f"{kind}: rules and owner", [["event", kind], ["person", kind]], [[one[0], one[2]] for one in out["got"]])
        is_(f"{kind}: no mail to the owner when it is taken", 0, out["mails"])
        is_(f"{kind}: words", True, {"server", "count", "last", "reason"} <= set(out["got"][1][3]) and out["got"][1][3]["count"] == 2)
        is_(f"{kind}: the mail as before when it is not", 1, told(A, fail.replace("CODE", code), takes=False)["mails"])
    out = told(A, "$care->update(['failures' => 1, 'mailed_at' => null]); \\Backups\\Notice::aboutServer($care, $server, 'store');")
    is_("one failure alone: nobody", ([], 0), (out["got"], out["mails"]))

    late = "$care->update(['next_at' => now()->addDay(), 'good_at' => now()->subDays(9), 'late_told_at' => null, 'mailed_at' => null]); \\Backups\\Told::late(); \\Backups\\Told::late();"
    out = told(A, late)
    is_("late: said once", [["event", "backup_late"], ["person", "backup_late"]], [[one[0], one[2]] for one in out["got"] if one[0] == "person" or one[1].startswith("Loss zrzur")])
    is_("not late: nobody", [], told(A, "$care->update(['good_at' => now(), 'late_told_at' => null]); \\Backups\\Told::late();")["got"])

    out = told(A, "\\Backups\\Notice::aboutPlace(\\Backups\\Place::query()->where('name', 'like', 'Loss main%')->first(), 'no_connection'); $care->update(['copy_failures' => 2, 'copy_mailed_at' => null]); \\Backups\\Notice::aboutCopy($care, $server, 'store_full');")
    is_("storages only to the rules", [["event", "storage_failed"], ["event", "copy_failed"]], [[one[0], one[2]] for one in out["got"]])
    is_("and their mails stay", True, out["mails"] >= 2)
    folder_ = do("php", "return \\Backups\\Place::query()->where('name', 'like', 'Loss main%')->first()->config['folder'];")
    is_("no folder of a storage in it", False, folder_ in json.dumps(out["got"]))
    do("sql", "update bakplus_cares set failures = 0, copy_failures = 0, mailed_at = null, copy_mailed_at = null, next_at = null, late_told_at = null where uuid = ?", [A])


def real_runs():
    """Through the real queue, without the bot: nothing breaks."""
    A = new("zrzur-run")
    sh(NODE, f"echo hello > '{folder(A)}/a.txt'")
    run, row = backup(A)
    is_("a backup", "done", run["status"])
    is_("bringing back", "done", back(A, row["id"], paths=["a.txt"], how="beside")["status"])
    for code, kind in (("null", "restore_done"), ("'not_held'", "restore_failed")):
        out = told(A, f"\\Backups\\Told::restored(\\Backups\\Run::query()->where(['uuid' => $server->uuid, 'kind' => 'restore'])->first(), $server, {code});")
        is_(kind, [["event", kind], ["person", kind]], [[one[0], one[2]] for one in out["got"]])
        is_(f"{kind} names the day", True, re.match(r"\d{4}-\d\d-\d\d \d\d:\d\d$", out["got"][1][3]["date"]) is not None)


play([("kinds", kinds), ("real runs", real_runs)])
