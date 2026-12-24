<?php

declare(strict_types=1);

namespace Backups;

use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\Server;

/** A server whose files are being replaced is not started in between. */
final readonly class HoldsPower implements SendsServerPower
{
    public function __construct(private SendsServerPower $inner) {}

    public function send(Server $server, string $signal): void
    {
        if (in_array($signal, ['start', 'restart'], true) && self::isRestoring($server)) {
            throw new DisplayException(Refusal::words('being_restored'));
        }
        $this->inner->send($server, $signal);
    }

    public static function isRestoring(Server $server): bool
    {
        return Tables::ask(fn (): bool => Run::query()->where(['uuid' => $server->uuid, 'kind' => 'restore', 'status' => 'running'])->where('data->how', '!=', 'beside')->exists(), false);
    }
}
