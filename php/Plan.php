<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;

/**
 * When the next backup is due. Times are meant as the clock on the wall of the chosen time zone shows them, so "at 4 in the morning"
 * stays that when summer time begins.
 */
final class Plan
{
    public const array KINDS = ['off', 'hours', 'daily', 'weekly'];

    /** @param array<string, mixed>|null $plan kind, every, at, days, zone */
    public static function next(?array $plan, CarbonImmutable $now, ?CarbonImmutable $before = null): ?CarbonImmutable
    {
        $kind = $plan['kind'] ?? 'off';
        if ($kind === 'off') {
            return null;
        }
        $here = $now->setTimezone($plan['zone'] ?? 'UTC');
        if ($kind === 'hours') {
            $every = max(1, (int) ($plan['every'] ?? 6)) * 3600;
            // In step with the one before, so that a late start does not push all the others.
            $from = $before?->getTimestamp() ?? $now->startOfHour()->getTimestamp();
            $steps = max(1, intdiv($now->getTimestamp() - $from, $every) + 1);

            return self::stored(CarbonImmutable::createFromTimestampUTC($from + $steps * $every));
        }
        [$hour, $minute] = array_map(intval(...), explode(':', $plan['at'] ?? '04:00'));
        $days = $kind === 'weekly' ? ($plan['days'] ?? [1]) : range(1, 7);
        for ($ahead = 0; $ahead <= 7; $ahead++) {
            $day = $here->startOfDay()->addDays($ahead)->setTime($hour, $minute);
            if ($day > $now && in_array($day->dayOfWeekIso, $days, true)) {
                return self::stored($day);
            }
        }

        return null;
    }

    /**
     * In the panel's own zone, in which the database reads it back. When the clocks go back an hour comes twice, and read back it would be
     * the first one, which is over: such a time moves behind that hour.
     */
    public static function stored(CarbonImmutable $time): CarbonImmutable
    {
        $time = $time->setTimezone(config('app.timezone'));
        while (CarbonImmutable::parse($time->format('Y-m-d H:i:s'), $time->getTimezone())->getTimestamp() !== $time->getTimestamp()) {
            $time = $time->addMinutes(30);
        }

        return $time;
    }

    /** The fewest hours between two backups of a plan. */
    public static function hoursBetween(array $plan): int
    {
        if ($plan['kind'] === 'hours') {
            return (int) $plan['every'];
        }

        return 24;
    }
}
