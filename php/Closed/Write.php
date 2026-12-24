<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\WritesFileContents;
use Pterodactyl\Models\Server;

final readonly class Write implements WritesFileContents
{
    public function __construct(private WritesFileContents $inner) {}

    public function write(Server $server, string $path, string $contents): void
    {
        Door::check($path);
        $this->inner->write($server, $path, $contents);
    }
}
