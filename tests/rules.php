<?php

// The calculation only: when the next backup is due, and which ones stay.
// docker cp tests/rules.php <panel>:/tmp/bakplus-rules.php && docker exec <panel> php /tmp/bakplus-rules.php
declare(strict_types=1);

use Backups\Keep;
use Backups\Plan;
use Carbon\CarbonImmutable;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once '/app/extensions/backups-plus/php/Plan.php';
require_once '/app/extensions/backups-plus/php/Keep.php';

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$next = fn (array $plan, string $now, ?string $before = null): ?string => Plan::next($plan, CarbonImmutable::parse($now, 'UTC'), $before === null ? null : CarbonImmutable::parse($before, 'UTC'))?->setTimezone('UTC')->format('Y-m-d H:i');
$vienna = ['kind' => 'daily', 'at' => '04:00', 'zone' => 'Europe/Vienna'];
$is('no plan', null, $next(['kind' => 'off'], '2026-01-10 12:00'));
$is('daily, tomorrow', '2026-01-11 03:00', $next($vienna, '2026-01-10 12:00'));
$is('daily, still today', '2026-01-10 03:00', $next($vienna, '2026-01-10 02:59'));
$is('daily, exactly now goes on', '2026-01-11 03:00', $next($vienna, '2026-01-10 03:00'));
$is('daily, the wall clock stays in summer', '2026-07-11 02:00', $next($vienna, '2026-07-10 12:00'));
$is('an hour that does not exist on the day the clocks change', '2026-03-29 01:30', $next(['kind' => 'daily', 'at' => '02:30', 'zone' => 'Europe/Vienna'], '2026-03-28 12:00'));
$is('an hour that comes twice is used once', '2026-10-26 01:30', $next(['kind' => 'daily', 'at' => '02:30', 'zone' => 'Europe/Vienna'], '2026-10-25 01:31'));
$is('weekly on sunday', '2026-01-11 03:00', $next(['kind' => 'weekly', 'days' => [7]] + $vienna, '2026-01-10 12:00'));
$is('weekly, the same day a week later', '2026-01-17 03:00', $next(['kind' => 'weekly', 'days' => [6]] + $vienna, '2026-01-10 12:00'));
$is('weekly, the nearest of several', '2026-01-12 03:00', $next(['kind' => 'weekly', 'days' => [3, 1]] + $vienna, '2026-01-11 12:00'));
$is('every six hours from the full hour', '2026-01-10 18:00', $next(['kind' => 'hours', 'every' => 6, 'zone' => 'UTC'], '2026-01-10 12:20'));
$is('every six hours in step with the one before', '2026-01-10 16:05', $next(['kind' => 'hours', 'every' => 6, 'zone' => 'UTC'], '2026-01-10 12:20', '2026-01-10 10:05'));
$is('every hour after a long pause, not all that were missed', '2026-01-10 13:05', $next(['kind' => 'hours', 'every' => 1, 'zone' => 'UTC'], '2026-01-10 12:20', '2026-01-01 10:05'));

$now = CarbonImmutable::parse('2026-06-15 12:00', 'UTC')->getTimestamp();
$daily = fn (int $many): array => array_map(fn (int $n): array => ['id' => $n, 'at' => $now - $n * 86400, 'kind' => 'plan', 'locked' => false], range(1, $many));
$rules = ['days' => 7, 'weeks' => 4, 'months' => 6, 'hand' => true];
$sort = fn (array $backups, array $rules, string $zone = 'UTC', int $most = 0): array => Keep::sort(array_map(fn (array $one): array => $one + ['whole' => true], $backups), $rules, $zone, $now, 14, $most);

$kept = $sort($daily(400), $rules);
$is('nothing is lost between staying and going', 400, count($kept['stay']) + count($kept['go']));
$is('the last seven days stay', [1, 2, 3, 4, 5, 6, 7], array_values(array_intersect(range(1, 7), array_keys($kept['stay']))));
// 14 June 2026 is a sunday: its week, and the three before, each with its sunday.
$is('four weeks stay', [1, 8, 15, 22], array_keys(array_filter($kept['stay'], fn (array $why): bool => in_array('week', $why, true))));
$is('six months stay', ['2026-06-14', '2026-05-31', '2026-04-30', '2026-03-31', '2026-02-28', '2026-01-31'], array_map(fn (int $id): string => gmdate('Y-m-d', $now - $id * 86400), array_keys(array_filter($kept['stay'], fn (array $why): bool => in_array('month', $why, true)))));
$is('sorting again deletes nothing more', [], $sort(array_values(array_filter($daily(400), fn (array $one): bool => isset($kept['stay'][$one['id']]))), $rules)['go']);
$is('no rules, all stay', [], $sort($daily(50), ['days' => 0, 'weeks' => 0, 'months' => 0, 'hand' => true])['go']);
$gap = [['id' => 1, 'at' => $now - 300 * 86400, 'kind' => 'plan', 'locked' => false], ['id' => 2, 'at' => $now - 301 * 86400, 'kind' => 'plan', 'locked' => false]];
$is('days without a backup do not count', [], $sort($gap, $rules)['go']);
$is('the newest always stays', [1], array_keys($sort($daily(3), ['days' => 1, 'weeks' => 0, 'months' => 0, 'hand' => true])['stay']));
$mixed = $daily(5);
$mixed[3]['locked'] = true;
$mixed[4]['kind'] = 'hand';
$one = ['days' => 1, 'weeks' => 0, 'months' => 0, 'hand' => true];
$is('locked and by hand stay', [1, 4, 5], array_keys($sort($mixed, $one)['stay']));
$is('by hand goes when wanted', [1, 4], array_keys($sort($mixed, ['hand' => false] + $one)['stay']));
$safety = [['id' => 9, 'at' => $now - 20 * 86400, 'kind' => 'safety', 'locked' => false], ['id' => 8, 'at' => $now - 5 * 86400, 'kind' => 'safety', 'locked' => false], ...$daily(1)];
$is('an old safety backup goes', [9 => 'safety'], $sort($safety, $rules)['go']);
$is('over the limit the oldest go', [5 => 'limit', 4 => 'limit'], $sort($daily(5), $rules, most: 3)['go']);
$is('the limit never takes what a person wanted', [3 => 'limit', 2 => 'limit'], $sort($mixed, $rules, most: 2)['go']);
$late = [['id' => 1, 'at' => gmmktime(23, 30, 0, 6, 14, 2026), 'kind' => 'plan', 'locked' => false], ['id' => 2, 'at' => gmmktime(12, 0, 0, 6, 14, 2026), 'kind' => 'plan', 'locked' => false]];
$is('one day in London time is two in Vienna', [[2], []], [array_keys($sort($late, $one)['go']), array_keys($sort($late, ['days' => 2] + $one, 'Europe/Vienna')['go'])]);

// Incomplete ones: they never push a complete one out, and are never the newest good one.
$holes = $daily(6);
foreach ([0, 1, 4] as $n) {
    $holes[$n]['whole'] = false;
}
$got = $sort($holes, $one);
$is('the newest complete one stays, not an incomplete one in its place', [true, ['newest', 'day']], [! isset($got['go'][3]), $got['stay'][3]]);
$is('incomplete ones do not count as a day', [4 => 'rules', 6 => 'rules'], array_filter($got['go'], fn (string $why): bool => $why === 'rules'));
$is('over the limit incomplete older ones go first', [5 => 'limit'], $sort($holes, ['days' => 7] + $one, most: 5)['go']);
$is('harder', [true, false, true, false, true], [Keep::isHarder(['days' => 1], ['days' => 7]), Keep::isHarder(['days' => 7], ['days' => 1]), Keep::isHarder(['hand' => false] + $rules, $rules), Keep::isHarder(['days' => 0, 'weeks' => 0, 'months' => 0], $rules), Keep::isHarder($rules, ['days' => 0, 'weeks' => 0, 'months' => 0])]);

echo $wrong === 0 ? "$asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
