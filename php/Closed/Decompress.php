<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\DecompressesFiles;
use Pterodactyl\Models\Server;

final readonly class Decompress implements DecompressesFiles
{
    public function __construct(private DecompressesFiles $inner) {}

    public function decompress(Server $server, ?string $root, string $file): void
    {
        Door::check($root);
        Door::check($root, $file);
        $this->inner->decompress($server, $root, $file);
    }
}
