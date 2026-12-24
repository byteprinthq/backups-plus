<?php

declare(strict_types=1);

namespace Backups\Closed;

use Pterodactyl\Contracts\Files\PullsFiles;
use Pterodactyl\Models\Server;

final readonly class Pull implements PullsFiles
{
    public function __construct(private PullsFiles $inner) {}

    public function pull(Server $server, string $url, ?string $directory, array $options): void
    {
        Door::check($directory);
        Door::check($directory, (string) ($options['filename'] ?? ''));
        $this->inner->pull($server, $url, $directory, $options);
    }
}
