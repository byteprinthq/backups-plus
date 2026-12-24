<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One piece of work: a backup, bringing back, a download, deleting, or a check.
 *
 * @property int $id
 * @property string|null $uuid
 * @property int $node_id
 * @property int|null $place_id
 * @property string $kind
 * @property string $status waiting, running, done, failed or stopped
 * @property string $step
 * @property array<string, mixed> $data
 * @property int|null $user_id
 * @property string|null $job
 * @property int|null $percent
 * @property string|null $now
 * @property bool $stopping
 * @property bool $hushed
 * @property string|null $code
 * @property string|null $detail
 * @property int $tries
 * @property int $starts
 * @property CarbonImmutable|null $beat_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $created_at
 */
final class Run extends Model
{
    public const array BUSY = ['waiting', 'running'];

    /** People wait for these; the others wait for nobody. */
    private const array ORDER = ['restore' => 0, 'download' => 1, 'mark' => 2, 'backup' => 3, 'forget' => 4, 'check' => 5];

    /** These wait until the server is free, whatever else is done for it. */
    private const array PATIENT = ['forget', 'mark'];

    /** Then the panel's machine works and the node has nothing to do, so it is free for others. */
    private const array ELSEWHERE = ['dump', 'dumping', 'import', 'importing'];

    protected $table = 'bakplus_runs';

    protected $guarded = [];

    protected $attributes = ['step' => 'begin', 'data' => '{}'];

    protected $casts = [
        'data' => 'array', 'stopping' => 'boolean', 'hushed' => 'boolean', 'percent' => 'integer', 'beat_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime',
        'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
    ];

    /** Puts it in line and starts what may start. @param array<string, mixed> $data */
    public static function add(string $kind, ?string $uuid, int $node, array $data = [], ?User $user = null, ?int $place = null): self
    {
        $run = Cache::lock('bakplus:line', 10)->block(8, function () use ($kind, $uuid, $node, $data, $user, $place): self {
            if ($uuid !== null && ! in_array($kind, self::PATIENT, true) && self::query()->where('uuid', $uuid)->whereIn('status', self::BUSY)->whereNotIn('kind', self::PATIENT)->exists()) {
                throw new Refusal('already', [], 409);
            }

            return self::query()->create(['kind' => $kind, 'uuid' => $uuid, 'node_id' => $node, 'place_id' => $place, 'status' => 'waiting', 'data' => $data, 'user_id' => $user?->id]);
        });
        self::go();

        return $run->refresh();
    }

    /** Starts as many of the waiting ones as their nodes allow. */
    public static function go(): void
    {
        $lock = Cache::lock('bakplus:line', 10);
        if (! $lock->get()) {
            // Whoever holds it, or the next minute, looks again.
            return;
        }
        try {
            $running = self::query()->where('status', 'running')->get();
            $waiting = self::query()->where('status', 'waiting')->orderBy('id')->limit(500)->get()->sortBy(fn (self $run): array => [self::ORDER[$run->kind] ?? 9, $run->id]);
            foreach ($waiting as $run) {
                $here = $running->where('node_id', $run->node_id)->whereNotIn('step', self::ELSEWHERE);
                if ($here->count() >= Options::number('per_node') || ($run->uuid !== null && $running->contains('uuid', $run->uuid))) {
                    continue;
                }
                // Deleting and checking want a place for themselves.
                $alone = in_array($run->kind, ['forget', 'mark', 'check'], true);
                if ($run->place_id !== null && $running->contains(fn (self $other): bool => $other->place_id === $run->place_id && ($alone || in_array($other->kind, ['forget', 'mark', 'check'], true)))) {
                    continue;
                }
                $run->update(['status' => 'running', 'started_at' => $run->started_at ?? CarbonImmutable::now(), 'beat_at' => CarbonImmutable::now()]);
                $running->push($run);
                Work::dispatch($run->id);
            }
        } finally {
            $lock->release();
        }
    }

    public function note(array $data): void
    {
        $this->update(['data' => array_merge($this->data, $data)]);
    }

    public function remark(string $code): void
    {
        $this->note(['remarks' => array_values(array_unique([...($this->data['remarks'] ?? []), $code]))]);
    }

    public function isBusy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function server(): ?Server
    {
        return $this->uuid === null ? null : Server::query()->where('uuid', $this->uuid)->first();
    }

    public function user(): ?User
    {
        return $this->user_id === null ? null : User::query()->find($this->user_id);
    }
}
