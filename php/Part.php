<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Node\Program;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/**
 * What one node saves at a place: a repository in a folder of its own, with a key of its own. A node only ever gets that key, so one
 * that was broken into cannot read what the others saved. Another node gets it for a single job: to bring back a server that has moved.
 *
 * @property int $id
 * @property int $place_id
 * @property int $number
 * @property int|null $node_id
 * @property \Carbon\CarbonImmutable|null $checked_at
 * @property string|null $check_code
 * @property \Carbon\CarbonImmutable|null $tried_at
 * @property string|null $try_code
 */
final class Part extends Model
{
    public $timestamps = false;

    protected $table = 'bakplus_parts';

    protected $guarded = [];

    protected $casts = ['number' => 'integer', 'node_id' => 'integer', 'checked_at' => 'immutable_datetime', 'tried_at' => 'immutable_datetime'];

    public static function of(Place $place, int $node): self
    {
        $spot = ['place_id' => $place->id, 'node_id' => $node];

        return self::query()->where($spot)->first() ?? Cache::lock("bakplus:parts:$place->id", 10)->block(8, function () use ($spot, $place): self {
            return self::query()->where($spot)->first() ?? self::query()->create($spot + ['number' => self::next($place)]);
        });
    }

    public static function next(Place $place): int
    {
        return 1 + (int) self::query()->where('place_id', $place->id)->max('number');
    }

    public function place(): Place
    {
        return Place::query()->find($this->place_id) ?? throw new Refusal('place_gone');
    }

    /** @return array<string, mixed> as the program on the node wants it */
    public function address(): array
    {
        return $this->place()->address($this->number);
    }

    /** Backups that lie here, as the first ones or as copies. @return Builder<Saved> */
    public function backups(): Builder
    {
        return Saved::query()->where(fn ($either) => $either->where('part_id', $this->id)->orWhere(fn ($copy) => $copy->where('second_part_id', $this->id)->whereNotNull('second_snapshot')));
    }

    /** The node that works here. When it is gone, any other can, unless the backups were on its own disk. */
    public function worker(): ?Node
    {
        $own = $this->node_id === null ? null : Node::query()->find($this->node_id);
        if ($own !== null || $this->place()->isLocal()) {
            return $own;
        }

        return Node::query()->orderBy('id')->get()->first(fn (Node $node): bool => Program::on($node)->whyNot('backup_exact') === null);
    }

    /** The program that looks into backups of this server here. Files that are hidden on the server that asks stay hidden. */
    public function program(string $host, ?Server $for = null): Program
    {
        $node = $this->worker() ?? throw new Refusal('node_gone');

        return Program::of(Worker::stand($host, $node, $for));
    }

    /**
     * The program starts anew where nothing lies. When backups were there before, that would hide a disk that is not mounted or an emptied
     * storage behind new "good" backups.
     */
    public function mustHold(Server $server): void
    {
        if ($this->backups()->exists() && Program::of($server)->backupServers($this->address()) === []) {
            throw new Refusal('store_empty', ['name' => $this->place()->name]);
        }
    }
}
