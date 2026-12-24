<?php

declare(strict_types=1);

namespace Backups\Closed;

use Backups\Files;
use Pterodactyl\Contracts\Files\CompressesFiles;
use Pterodactyl\Models\Server;

final readonly class Compress implements CompressesFiles
{
    public function __construct(private CompressesFiles $inner) {}

    public function compress(Server $server, ?string $root, array $files): array
    {
        foreach ($files as $file) {
            Door::check($root, (string) $file);
        }
        // The whole server in one archive has our folder in it, so its files are named one by one.
        if (array_any($files, fn (mixed $file): bool => Door::clean($root ?? '', (string) $file) === '')) {
            [$root, $files] = ['/', Files::top($server)];
        }

        return $this->inner->compress($server, $root, $files);
    }
}
