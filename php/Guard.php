<?php

declare(strict_types=1);

namespace Backups;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What a person needs: the right for backups, and the panel's own right for what is then done with the files. */
final class Guard
{
    public const array RIGHTS = ['view', 'make', 'restore', 'delete', 'download', 'plan'];

    private const array NEEDS = [
        'view' => ['ext.backups-plus.view'],
        'panel' => ['backup.read'],
        'files' => ['ext.backups-plus.view', 'file.read'],
        'make' => ['ext.backups-plus.view', 'ext.backups-plus.make'],
        'restore' => ['ext.backups-plus.view', 'ext.backups-plus.restore', 'file.read', 'file.create', 'file.update'],
        // Files that are not in the backup go away.
        'exact' => ['file.delete'],
        'stop' => ['control.stop'],
        'start' => ['control.start'],
        'databases' => ['database.read', 'database.update'],
        'passwords' => ['database.view_password'],
        'delete' => ['ext.backups-plus.view', 'ext.backups-plus.delete'],
        'download' => ['ext.backups-plus.view', 'ext.backups-plus.download', 'file.read', 'file.read-content'],
        'plan' => ['ext.backups-plus.view', 'ext.backups-plus.plan'],
    ];

    public static function can(User $user, Server $server, string $what): bool
    {
        return array_all(self::NEEDS[$what], fn (string $right): bool => $user->can($right, $server));
    }

    public static function let(User $user, Server $server, string ...$all): void
    {
        foreach ($all as $what) {
            abort_unless(self::can($user, $server, $what), 403, Refusal::words('no_right_'.(in_array($what, ['stop', 'start', 'databases', 'passwords', 'exact'], true) ? $what : 'here')));
        }
    }
}
