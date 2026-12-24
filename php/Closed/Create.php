<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\CreatesDirectories;
use Pterodactyl\Models\Server;

final readonly class Create implements CreatesDirectories
{
    public function __construct(private CreatesDirectories $inner) {}

    public function create(Server $server, string $name, string $root): void
    {
        Door::check($root, $name);
        $this->inner->create($server, $name, $root);
    }
}
