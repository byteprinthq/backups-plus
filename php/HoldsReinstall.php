<?php

declare(strict_types=1);

namespace Backups;

use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\Server;

/** Installing anew and bringing back at the same time would leave a mixture of both. */
final readonly class HoldsReinstall implements ReinstallsServers
{
    public function __construct(private ReinstallsServers $inner) {}

    public function reinstall(Server $server): Server
    {
        if (HoldsPower::isRestoring($server)) {
            throw new DisplayException(Refusal::words('being_restored'));
        }

        return $this->inner->reinstall($server);
    }
}
