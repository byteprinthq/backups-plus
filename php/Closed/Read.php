<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\ReadsFileContents;
use Pterodactyl\Models\Server;

final readonly class Read implements ReadsFileContents
{
    public function __construct(private ReadsFileContents $inner) {}

    public function read(Server $server, string $path, ?int $maxBytes = null): string
    {
        Door::check($path);

        return $this->inner->read($server, $path, $maxBytes);
    }
}
