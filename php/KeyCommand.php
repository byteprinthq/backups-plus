<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Console\Command;

/** For the day the key was not kept: whoever is on the machine of the panel can read it once more. */
final class KeyCommand extends Command
{
    protected $signature = 'backups-plus:key {place? : number or name of the place}';

    protected $description = 'Shows the keys the backups at a place are encrypted with';

    public function handle(): int
    {
        $asked = $this->argument('place');
        $place = $asked === null ? null : Place::query()->where(is_numeric($asked) ? 'id' : 'name', $asked)->first();
        if ($place === null) {
            $this->table(['Number', 'Name', 'Kind'], Place::query()->orderBy('id')->get()->map(fn (Place $place): array => [$place->id, $place->name, $place->kind])->all());

            return $asked === null ? self::SUCCESS : self::FAILURE;
        }
        $sheet = $place->sheet();
        $this->line("Key of the storage: {$sheet['key']}");
        $this->line("Key of the databases: {$sheet['databases']}");
        $this->table(['Node', 'Folder', 'Key'], array_map(fn (array $part): array => [$part['node'] ?? '-', $part['folder'], $part['key']], $sheet['parts']));

        return self::SUCCESS;
    }
}
