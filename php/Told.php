<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What goes to Zrzur, when the extension Zrzur Bot is there. Reasons are sentences for people, never what a storage answered. */
final class Told
{
    /** @param array<string, string|int> $words @return bool the owner of the server needs no mail any more */
    public static function server(string $kind, Care $care, Server $server, array $words = [], ?string $code = null): bool
    {
        $url = url("/server/$server->uuidShort/backups-plus");
        $all = fn (): array => ['server' => $server->name, 'last' => self::time($care, $care->good_at) ?? (string) trans('ext-backups-plus::zrzur.no_good_one'), ...($code === null ? [] : ['reason' => Refusal::words($code)]), ...$words];
        Zrzur::event($kind, $server, $all(), $url);
        $owner = $server->user;

        return $owner instanceof User && Zrzur::person($owner, $kind, Language::of($owner, $all), $url);
    }

    /** Only for the rules of the administrator. @param array<string, string|int> $words */
    public static function owner(string $kind, ?Server $server, array $words, string $code): void
    {
        Zrzur::event($kind, $server, ['reason' => Refusal::words($code), ...$words], url('/panel/backups-plus'));
    }

    public static function restored(Run $run, Server $server, ?string $code = null): void
    {
        $care = Care::of($server);
        $saved = Saved::query()->find($run->data['backup'] ?? 0);
        self::server($code === null ? 'restore_done' : 'restore_failed', $care, $server, ['date' => self::time($care, $saved?->made_at) ?? '?'], $code);
    }

    /** Once, until there is a good one again. A server that is suspended or closed by Plans gets none, and its people know that. */
    public static function late(): void
    {
        $since = CarbonImmutable::now()->subDays(Options::number('late_days'));
        $cares = Care::query()->whereNull('gone_at')->whereNull('late_told_at')->whereNotNull('next_at')->where(fn ($query) => $query->where('good_at', '<', $since)->orWhere(fn ($query) => $query->whereNull('good_at')->where('created_at', '<', $since)))->lazyById(200);
        foreach ($cares as $care) {
            $server = $care->server();
            if ($server === null || $server->status !== null || ! $care->isLate() || ! Allowed::open($server)) {
                continue;
            }
            $care->update(['late_told_at' => CarbonImmutable::now()]);
            self::server('backup_late', $care, $server);
        }
    }

    private static function time(Care $care, ?CarbonImmutable $at): ?string
    {
        return $at?->setTimezone($care->zone())->format('Y-m-d H:i');
    }
}
