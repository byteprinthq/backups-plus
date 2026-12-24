<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Console\Command;
use Pterodactyl\Models\Database;

/** Started by a run for one database, see Dumps. */
final class DatabaseCommand extends Command
{
    protected $signature = 'backups-plus:database {run} {database} {what}';

    protected $description = 'Writes out or brings back one database for a backup that runs';

    protected $hidden = true;

    public function handle(): int
    {
        $run = Run::query()->where('status', 'running')->find((int) $this->argument('run'));
        $what = $this->argument('what');
        // Only what the run is waiting for.
        if ($run === null || ! in_array($what, ['write', 'read'], true) || ($run->data['base']['id'] ?? null) !== (int) $this->argument('database') || $run->step !== ($what === 'write' ? 'dumping' : 'importing')) {
            return self::FAILURE;
        }
        $server = $run->server();
        $database = $server?->databases()->with('host')->find((int) $this->argument('database'));
        if ($database === null) {
            return self::FAILURE;
        }
        Dumps::work($run, $database, $what);

        return self::SUCCESS;
    }
}
