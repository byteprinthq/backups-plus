<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Models\Server;

/** What is deleted may only be moved into a trash, where others could read it. */
final readonly class Delete implements DeletesFiles
{
    public function __construct(private DeletesFiles $inner) {}

    public function delete(Server $server, ?string $root, array $files): void
    {
        foreach ($files as $file) {
            Door::check($root, (string) $file);
        }
        $this->inner->delete($server, $root, $files);
    }
}
