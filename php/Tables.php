<?php

declare(strict_types=1);

namespace Backups;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * An update whose database step did not run leaves a table or a column missing. The panel and its servers have to go on working then,
 * and the log says it once a day instead of every minute.
 */
final class Tables
{
    private static bool $saying = false;

    public static function lack(?Throwable $trouble): bool
    {
        return $trouble instanceof QueryException && in_array($trouble->errorInfo[0] ?? null, ['42S02', '42S22'], true) && str_contains($trouble->getSql(), 'bakplus_');
    }

    /** Whether this was in the log already today. */
    public static function known(Throwable $trouble): bool
    {
        return ! self::$saying && $trouble instanceof QueryException && self::lack($trouble) && ! Cache::add('bakplus:lack:'.md5((string) ($trouble->errorInfo[2] ?? '')), true, 86400);
    }

    /** Into the log. In a command the panel's handler is wrapped and does not ask us, so it is asked here. */
    public static function say(Throwable $trouble): void
    {
        if (self::known($trouble)) {
            return;
        }
        self::$saying = true;
        try {
            report($trouble);
        } finally {
            self::$saying = false;
        }
    }

    /** For what the panel itself does with a server: it must not fail because of us. */
    public static function ask(Closure $work, mixed $otherwise = null): mixed
    {
        try {
            return $work();
        } catch (QueryException $trouble) {
            if (! self::lack($trouble)) {
                throw $trouble;
            }
            self::say($trouble);

            return $otherwise;
        }
    }
}
