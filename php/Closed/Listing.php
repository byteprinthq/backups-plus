<?php

declare(strict_types=1);

namespace Backups\Closed;

use Backups\Files as Own;
use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Models\Server;

final readonly class Listing implements ListsDirectories
{
    public function __construct(private ListsDirectories $inner) {}

    public function list(Server $server, string $directory = '/'): array
    {
        Door::check($directory);
        $files = $this->inner->list($server, $directory);

        return Door::clean($directory) !== '' ? $files : array_values(array_filter($files, fn (array $file): bool => $file['name'] !== Own::HOME));
    }
}
