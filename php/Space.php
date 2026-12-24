<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Support\Facades\DB;

/** How much the backups of a server need where they lie. The node counts equal data once; until it has counted, what each one added is summed up. */
final class Space
{
    public static function note(string $host, int $part, ?int $bytes): void
    {
        if ($bytes !== null) {
            DB::table('bakplus_space')->updateOrInsert(['host' => $host, 'part_id' => $part], ['bytes' => $bytes]);
        }
    }

    public static function of(string $uuid): int
    {
        return self::all([$uuid])[$uuid] ?? 0;
    }

    /**
     * @param  list<string>|null  $uuids
     * @return array<string, int>
     */
    public static function all(?array $uuids = null): array
    {
        $sums = Saved::query()->toBase()->when($uuids !== null, fn ($query) => $query->whereIn('uuid', $uuids))
            ->groupBy('uuid', 'host', 'part_id')->selectRaw('uuid, host, part_id, sum(added) as added')->get();
        $known = [];
        foreach (DB::table('bakplus_space')->whereIn('host', $sums->pluck('host')->unique()->all())->get() as $row) {
            $known["$row->host $row->part_id"] = (int) $row->bytes;
        }
        $all = [];
        foreach ($sums as $row) {
            $all[$row->uuid] = ($all[$row->uuid] ?? 0) + ($known["$row->host $row->part_id"] ?? (int) $row->added);
        }

        return $all;
    }
}
