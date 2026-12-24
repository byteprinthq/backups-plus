<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\CopiesFiles;
use Pterodactyl\Models\Server;

final readonly class Copy implements CopiesFiles
{
    public function __construct(private CopiesFiles $inner) {}

    public function copy(Server $server, string $location): void
    {
        Door::check($location);
        $this->inner->copy($server, $location);
    }
}
