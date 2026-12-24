<?php

declare(strict_types=1);

namespace Backups;

use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel chose, with the values it has at first. */
final class Options
{
    private const array FIRST = [
        'per_node' => 1, 'count' => 30, 'space' => 0, 'hours' => 1, 'plan' => 'off', 'safety_days' => 14, 'gone_days' => 30,
        'late_days' => 3, 'check_days' => 7, 'check_part' => 5, 'mail_person' => true, 'mail' => '', 'hush_minutes' => 20, 'database_mb' => 200, 'games' => [],
    ];

    private static ?ExtensionSettings $settings = null;

    /** The queue's worker lives for hours and keeps what it has read, so every job begins with this. */
    public static function fresh(): void
    {
        self::$settings = null;
    }

    public static function get(string $key): mixed
    {
        return (self::$settings ??= new ExtensionSettings('backups-plus'))->get($key) ?? self::FIRST[$key];
    }

    public static function number(string $key): int
    {
        return (int) self::get($key);
    }

    /** @return list<Setting> */
    public static function form(): array
    {
        $number = fn (string $key, int $least, int $most, string $tab): Setting => Setting::make($key, $key, self::FIRST[$key], ['required', 'integer', "min:$least", "max:$most"])
            ->label(self::word($key))->help(self::word("{$key}_help"))->field('number')->tab(self::word("tab_$tab"));

        return [
            $number('count', 0, 10000, 'limits'),
            $number('space', 0, 100_000_000, 'limits'),
            $number('hours', 1, 168, 'limits'),
            $number('per_node', 1, 10, 'limits'),
            Setting::make('plan', 'plan', self::FIRST['plan'], ['required', 'in:off,daily,weekly'])->label(self::word('plan'))->help(self::word('plan_help'))
                ->field('select', [['value' => 'off', 'label' => self::word('plan_off')], ['value' => 'daily', 'label' => self::word('plan_daily')], ['value' => 'weekly', 'label' => self::word('plan_weekly')]])->tab(self::word('tab_limits')),
            $number('safety_days', 1, 365, 'keep'),
            $number('gone_days', 0, 3650, 'keep'),
            $number('check_days', 0, 365, 'watch'),
            $number('check_part', 0, 100, 'watch'),
            $number('late_days', 1, 365, 'watch'),
            Setting::make('mail_person', 'mail_person', true, ['required', 'boolean'])->label(self::word('mail_person'))->help(self::word('mail_person_help'))->field('toggle')->tab(self::word('tab_watch')),
            Setting::make('mail', 'mail', '', ['nullable', 'email', 'max:191'])->label(self::word('mail'))->help(self::word('mail_help'))->tab(self::word('tab_watch')),
            $number('hush_minutes', 1, 240, 'games'),
            $number('database_mb', 0, 2000, 'games'),
        ];
    }

    private static function word(string $key): string
    {
        return (string) trans("ext-backups-plus::settings.$key");
    }
}
