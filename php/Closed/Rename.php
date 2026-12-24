<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\RenamesFiles;
use Pterodactyl\Models\Server;

final readonly class Rename implements RenamesFiles
{
    public function __construct(private RenamesFiles $inner) {}

    public function rename(Server $server, ?string $root, array $files): void
    {
        foreach ($files as $file) {
            Door::check($root, (string) ($file['from'] ?? ''));
            Door::check($root, (string) ($file['to'] ?? ''));
        }
        $this->inner->rename($server, $root, $files);
    }
}
