<?php

// What reaches Zrzur with the real Zrzur Bot of a test panel, against its own pretended Zrzur. See zrzur_real.sh.

use Backups\Care;
use Backups\Notice;
use Backups\Run;
use Backups\Told;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
require __DIR__.'/api/zrzur.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null']);
Notification::fake();
if (ZrzurBot\Bot::ready()) {
    echo "This panel has a bot of its own. Nothing was tried.\n";
    exit(2);
}
$asked = $wrong = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $name: wanted ".json_encode($want, JSON_UNESCAPED_UNICODE).', got '.json_encode($got, JSON_UNESCAPED_UNICODE)."\n";
    }
};
$name = 'bakplus-'.Str::lower(Str::random(6));
$person = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'name_first' => 'Backups', 'name_last' => 'Test', 'password' => Str::random(60), 'language' => 'de', 'root_admin' => false]);
// Never saved: only what the messages look at.
$server = Server::query()->where('name', 'Survival')->firstOrFail()->replicate();
$server->forceFill(['uuid' => (string) Str::uuid(), 'uuidShort' => 'bakplus0', 'name' => 'Blockwelt', 'owner_id' => $person->id])->setRelation('user', $person);
$private = ZrzurBot\Bot::privateNetwork();
$kinds = ['backup_failed', 'backup_incomplete', 'backup_late', 'restore_done', 'restore_failed', 'backup_done'];
$mine = fn () => ZrzurBot\Entry::query()->where('kind', 'person')->where('user_id', $person->id);
$mails = function () use ($person): int {
    $count = Notification::sent($person, Notice::class)->count();
    Notification::fake();

    return $count;
};
$fail = function (string $code) use ($server): void {
    $care = Care::of($server);
    $care->update(['failures' => 2, 'mailed_at' => null]);
    Notice::aboutServer($care, $server, $code);
};
$run = (new Run())->forceFill(['uuid' => $server->uuid, 'kind' => 'restore', 'data' => ['backup' => 0]]);
$all = [
    'backup_failed' => [fn () => $fail('store'), 'haben nicht geklappt'],
    'backup_incomplete' => [fn () => $fail('incomplete'), 'fehlen Dateien'],
    'backup_late' => [fn () => Told::server('backup_late', Care::of($server), $server), 'seit Tagen kein gutes'],
    'restore_done' => [fn () => Told::restored($run, $server), 'wurde auf Blockwelt'],
    'restore_failed' => [fn () => Told::restored($run, $server, 'not_held'), 'konnte auf Blockwelt nicht'],
    'backup_done' => [fn () => Told::server('backup_done', Care::of($server), $server), 'ist fertig'],
];
try {
    $token = 'pretended_'.bin2hex(random_bytes(24));
    store(function (array &$all) use ($token): void {
        $all = ['token' => $token, 'me' => ['_id' => '01ZB0T000000000000000000AA'], 'server' => ['_id' => '01SERVER0000000000000000AA', 'channels' => []], 'messages' => [], 'interactions' => [], 'log' => []];
    });
    foreach (['api' => 'http://127.0.0.1:9177', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA', 'private_network' => true] as $key => $value) {
        ZrzurBot\Bot::settings()->set($key, $value);
    }
    ZrzurBot\Bot::settings()->setSecret('token', $token);

    $known = array_filter(ZrzurBot\Kinds::all(), fn (string $id): bool => str_starts_with($id, 'backups-plus.'), ARRAY_FILTER_USE_KEY);
    $is('the bot knows the kinds', 8, count($known));
    $is('storages are not for people', [false, false], [$known['backups-plus.storage_failed']['person'], $known['backups-plus.copy_failed']['person']]);
    $fail('store');
    $is('not connected: the mail', [1, 0], [$mails(), $mine()->count()]);
    ZrzurBot\Link::query()->create(['user_id' => $person->id, 'zrzur_id' => '01ZB0T000000000000000BAKP0', 'name' => $name]);
    $fail('store');
    $is('connected, nothing chosen: the mail', [1, 0], [$mails(), $mine()->count()]);
    $choose = fn (array $choices): mixed => ZrzurBot\Prefs::query()->updateOrCreate(['user_id' => $person->id], ['chosen_at' => now(), 'choices' => $choices]);
    $choose([]);
    $all['backup_done'][0]();
    $is('a good backup is not said unless wanted', 0, $mine()->count());
    $choose(['backups-plus.backup_failed' => ['zrzur' => false, 'mail' => false]]);
    $fail('store');
    $is('neither', [0, 0], [$mails(), $mine()->count()]);
    $choose(array_fill_keys(array_map(fn (string $kind): string => "backups-plus.$kind", $kinds), ['zrzur' => true, 'mail' => false]));
    foreach ($all as $kind => [$do, $part]) {
        $do();
        $is("$kind: only Zrzur", [0, ["backups-plus.$kind"]], [$mails(), $mine()->pluck('event')->all()]);
        ZrzurBot\Send::run();
        $sent = store(fn (array &$all): mixed => $all['messages']);
        $last = (string) json_encode(end($sent), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $is("$kind: arrives, in the language of the person, with the way to the page: $last", [true, true, true], [$mine()->value('state') === 'sent', str_contains($last, $part), str_contains($last, '/server/bakplus0/backups-plus')]);
        $is("$kind: every name was filled in", 0, preg_match('/:(server|count|last|reason|date|storage)\b/', $last));
        $mine()->delete();
    }
} finally {
    ZrzurBot\Entry::query()->where('user_id', $person->id)->delete();
    ZrzurBot\Link::query()->where('user_id', $person->id)->delete();
    ZrzurBot\Prefs::query()->whereKey($person->id)->delete();
    ZrzurBot\AdminController::clear();
    ZrzurBot\Bot::settings()->set('private_network', $private);
    Care::query()->where('uuid', $server->uuid)->delete();
    $person->delete();
}
echo $wrong === 0 ? "All $asked fine.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
