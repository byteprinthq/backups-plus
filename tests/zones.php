<?php

// What is stored comes back as the same moment, whatever zone the panel is set to and also when the clocks change in between.
// docker exec -i <panel> php < tests/zones.php
declare(strict_types=1);

use Backups\Care;
use Backups\Part;
use Backups\Plan;
use Backups\Saved;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$connection = config('database.default');
$as = function (string $zone, string $moment) use ($connection): void {
    config(['app.timezone' => $zone, "database.connections.$connection.timezone" => CarbonImmutable::parse($moment, 'UTC')->setTimezone($zone)->getTimezone()->toOffsetName()]);
    date_default_timezone_set($zone);
    DB::purge($connection);
};
$uuid = (string) Str::uuid();
$utc = fn (?CarbonImmutable $time): ?string => $time === null ? null : gmdate('Y-m-d H:i', $time->getTimestamp());
$night = fn (string $zone, string $at = '04:00'): array => ['kind' => 'daily', 'at' => $at, 'zone' => $zone];
$cases = [
    ['a day in winter', $night('Europe/Vienna'), '2026-01-10 12:00', '2026-01-11 03:00'],
    ['a day in summer', $night('Europe/Vienna'), '2026-07-10 12:00', '2026-07-11 02:00'],
    ['the night Europe goes to summer time', $night('Europe/Vienna'), '2026-03-28 12:00', '2026-03-29 02:00'],
    ['the night America goes to summer time', $night('America/New_York'), '2026-03-07 12:00', '2026-03-08 08:00'],
    ['the night Europe goes back', $night('Europe/Vienna'), '2026-10-24 12:00', '2026-10-25 03:00'],
    ['the night America goes back', $night('America/New_York'), '2026-10-31 12:00', '2026-11-01 09:00'],
    ['every six hours', ['kind' => 'hours', 'every' => 6, 'zone' => 'UTC'], '2026-07-10 12:20', '2026-07-10 18:00'],
];
try {
    foreach (['UTC', 'Europe/Berlin', 'America/New_York'] as $zone) {
        foreach ($cases as [$what, $plan, $now, $want]) {
            $as($zone, $now);
            Care::query()->updateOrCreate(['uuid' => $uuid], ['name' => 'Zones', 'node_id' => 1, 'plan' => $plan, 'next_at' => Plan::next($plan, CarbonImmutable::parse($now, 'UTC'))]);
            $is("$zone, $what", $want, $utc(Care::query()->find($uuid)->next_at));
            // The panel tells the database another offset from the moment the clocks have changed.
            $as($zone, $want);
            $is("$zone, $what, read afterwards", $want, $utc(Care::query()->find($uuid)->next_at));
        }
        // An hourly plan through the hour that comes twice: always later than now, or it would be due every minute.
        foreach (['2026-10-25 00:06', '2026-10-25 00:36', '2026-11-01 05:06', '2026-11-01 05:36'] as $now) {
            $as($zone, $now);
            $at = CarbonImmutable::parse($now, 'UTC');
            Care::query()->whereKey($uuid)->update(['next_at' => Plan::next(['kind' => 'hours', 'every' => 1, 'zone' => 'UTC'], $at, $at->subMinute())]);
            $is("$zone, hourly at $now is not due at once", true, Care::query()->find($uuid)->next_at > $at);
        }
        $as($zone, '2026-07-10 12:00');
        $part = (new Part)->forceFill(['id' => 0, 'place_id' => 0, 'number' => 1]);
        Saved::compare($uuid, $uuid, $part, [['id' => str_repeat('a', 64), 'time' => '2026-07-01T10:15:00+02:00', 'files' => 1, 'size' => 1, 'added' => 1, 'tags' => []]]);
        $is("$zone, a backup found again", '2026-07-01 08:15', $utc(Saved::query()->where('uuid', $uuid)->first()?->made_at));
        Saved::query()->where('uuid', $uuid)->delete();
    }
} finally {
    Care::query()->whereKey($uuid)->delete();
    Saved::query()->where('uuid', $uuid)->delete();
}
echo $wrong === 0 ? "$asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
