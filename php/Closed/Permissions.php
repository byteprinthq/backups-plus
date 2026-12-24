<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\ChangesFilePermissions;
use Pterodactyl\Models\Server;

final readonly class Permissions implements ChangesFilePermissions
{
    public function __construct(private ChangesFilePermissions $inner) {}

    public function change(Server $server, ?string $root, array $files): void
    {
        foreach ($files as $file) {
            Door::check($root, (string) ($file['file'] ?? ''));
        }
        $this->inner->change($server, $root, $files);
    }
}
