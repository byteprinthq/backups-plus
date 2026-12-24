<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;

/**
 * Which backups stay. The newest of each of the last days, weeks and months that have one, counted in the time zone of the plan. What
 * is locked, the newest of all and (unless it is wanted otherwise) what was made by hand stay in any case.
 *
 * A backup something is missing in never counts: it takes the place of no complete one, and it stays until a later complete one has been
 * there for a while.
 */
final class Keep
{
    public const array DEFAULT = ['days' => 7, 'weeks' => 4, 'months' => 6, 'hand' => true];

    private const array SPANS = ['days' => ['day', 'Y-m-d'], 'weeks' => ['week', 'o-W'], 'months' => ['month', 'Y-m']];

    /**
     * @param  list<array{id: int, at: int, kind: string, locked: bool, whole: bool}>  $backups
     * @param  array<string, mixed>  $rules
     * @param  int  $most  so many at most, 0 for no limit
     * @return array{stay: array<int, list<string>>, go: array<int, string>} why each one stays, or why it goes
     */
    public static function sort(array $backups, array $rules, string $zone, int $now, int $safetyDays, int $most = 0): array
    {
        usort($backups, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
        $rules += self::DEFAULT;
        $all = $rules['days'] + $rules['weeks'] + $rules['months'] === 0;
        $stay = $go = [];
        $seen = ['days' => [], 'weeks' => [], 'months' => []];
        $newest = array_find($backups, fn (array $one): bool => $one['whole']) ?? $backups[0] ?? null;
        foreach ($backups as $backup) {
            $why = [];
            if ($backup['locked']) {
                $why[] = 'locked';
            }
            if ($backup['id'] === $newest['id']) {
                $why[] = 'newest';
            }
            if ($backup['kind'] === 'safety') {
                if ($backup['at'] > $now - $safetyDays * 86400) {
                    $why[] = 'safety';
                }
            } elseif ($backup['kind'] === 'hand' && $rules['hand']) {
                $why[] = 'hand';
            } elseif (! $backup['whole']) {
                if ($backup['at'] >= $newest['at'] || ! $newest['whole'] || $backup['at'] > $now - $safetyDays * 86400) {
                    $why[] = 'incomplete';
                }
            } elseif ($all) {
                $why[] = 'all';
            } else {
                $time = CarbonImmutable::createFromTimestamp($backup['at'], $zone);
                foreach (self::SPANS as $rule => [$word, $format]) {
                    $span = $time->format($format);
                    if (count($seen[$rule]) < $rules[$rule] && ! isset($seen[$rule][$span])) {
                        $seen[$rule][$span] = true;
                        $why[] = $word;
                    }
                }
            }
            if ($why === []) {
                $go[$backup['id']] = match (true) {
                    $backup['kind'] === 'safety' => 'safety',
                    ! $backup['whole'] => 'incomplete',
                    default => 'rules',
                };
            } else {
                $stay[$backup['id']] = $why;
            }
        }
        // Over the limit the oldest go first, but nothing a person wanted to have.
        $broken = array_column(array_filter($backups, fn (array $one): bool => ! $one['whole'] && $newest['whole'] && $one['at'] < $newest['at']), 'id');
        foreach ([...array_reverse($broken), ...array_reverse(array_keys($stay))] as $id) {
            if ($most === 0 || count($stay) <= $most) {
                break;
            }
            if (isset($stay[$id]) && array_intersect($stay[$id], ['locked', 'newest', 'hand', 'safety']) === []) {
                unset($stay[$id]);
                $go[$id] = 'limit';
            }
        }

        return ['stay' => $stay, 'go' => $go];
    }

    /** Do these rules keep less than those, now or some day? @param array<string, mixed> $new @param array<string, mixed> $old */
    public static function isHarder(array $new, array $old): bool
    {
        $new += self::DEFAULT;
        $old += self::DEFAULT;
        // None of the three means that all stay.
        $all = fn (array $rules): bool => $rules['days'] + $rules['weeks'] + $rules['months'] === 0;
        $less = $all($old) ? ! $all($new) : ! $all($new) && array_any(array_keys(self::SPANS), fn (string $span): bool => $new[$span] < $old[$span]);

        return $less || ($old['hand'] && ! $new['hand']);
    }
}
