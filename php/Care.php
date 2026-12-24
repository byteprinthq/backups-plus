<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * What is agreed for one server and how it stands.
 *
 * @property string $uuid
 * @property string $name
 * @property int $node_id
 * @property array<string, mixed>|null $plan
 * @property array<string, mixed>|null $keep
 * @property CarbonImmutable|null $rules_from
 * @property list<int>|null $goes
 * @property string|null $ignored
 * @property bool $databases
 * @property array<string, int|null>|null $limits
 * @property int $failures
 * @property string|null $failed_code
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $mailed_at
 * @property CarbonImmutable|null $good_at
 * @property CarbonImmutable|null $late_told_at
 * @property int $copy_failures
 * @property CarbonImmutable|null $copy_mailed_at
 * @property CarbonImmutable|null $next_at
 * @property CarbonImmutable|null $looked_at
 * @property CarbonImmutable|null $gone_at
 * @property CarbonImmutable $created_at
 */
final class Care extends Model
{
    public $incrementing = false;

    protected $table = 'bakplus_cares';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'plan' => 'array', 'keep' => 'array', 'goes' => 'array', 'databases' => 'boolean', 'limits' => 'array', 'failed_at' => 'immutable_datetime', 'mailed_at' => 'immutable_datetime',
        'good_at' => 'immutable_datetime', 'next_at' => 'immutable_datetime', 'looked_at' => 'immutable_datetime', 'gone_at' => 'immutable_datetime', 'rules_from' => 'immutable_datetime', 'late_told_at' => 'immutable_datetime', 'copy_mailed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
    ];

    public static function of(Server $server): self
    {
        $care = self::query()->find($server->uuid);
        if ($care !== null) {
            return $care;
        }
        $plan = match (Options::get('plan')) {
            // Not all at the same minute: the place in the night comes from the number of the server.
            'daily' => ['kind' => 'daily', 'at' => sprintf('%02d:%02d', 1 + $server->id % 5, $server->id * 7 % 60), 'zone' => config('app.timezone')],
            'weekly' => ['kind' => 'weekly', 'days' => [1 + $server->id % 7], 'at' => sprintf('%02d:%02d', 1 + $server->id % 5, $server->id * 7 % 60), 'zone' => config('app.timezone')],
            default => null,
        };

        // Two requests at once must not both make it.
        return self::query()->createOrFirst(['uuid' => $server->uuid], ['name' => $server->name, 'node_id' => $server->node_id, 'plan' => $plan, 'next_at' => Plan::next($plan, CarbonImmutable::now())])->refresh();
    }

    public function zone(): string
    {
        return $this->plan['zone'] ?? config('app.timezone');
    }

    /** Its own limit, or the one for all. 0: none. Plans can only make the gap between backups longer: a number there never takes a backup away. */
    public function limit(string $what): int
    {
        $own = (int) ($this->limits[$what] ?? Options::number($what));
        $server = $what === 'hours' ? $this->server() : null;

        return $server === null ? $own : max($own, (int) Allowed::limit($server, 'hours', 1));
    }

    public function server(): ?Server
    {
        return Server::query()->where('uuid', $this->uuid)->first();
    }

    /** A plan is there, but for days nothing good came of it. */
    public function isLate(): bool
    {
        $since = $this->good_at ?? $this->created_at;

        return $this->next_at !== null && $since < CarbonImmutable::now()->subDays(Options::number('late_days'));
    }

    /**
     * What the rules would do with the backups there are.
     *
     * @param  array<string, mixed>|null  $keep  other rules than the ones that count, to try them out
     * @return array{stay: array<int, list<string>>, go: array<int, string>}
     */
    public function sort(?array $keep = null, ?string $zone = null, ?CarbonImmutable $at = null): array
    {
        $backups = Saved::query()->where('uuid', $this->uuid)->get()->map(fn (Saved $saved): array => ['id' => $saved->id, 'at' => $saved->made_at->getTimestamp(), 'kind' => $saved->kind, 'locked' => $saved->locked, 'whole' => $saved->whole])->values()->all();

        return Keep::sort($backups, $keep ?? $this->keep ?? Keep::DEFAULT, $zone ?? $this->zone(), $at?->getTimestamp() ?? time(), Options::number('safety_days'), $this->limit('count'));
    }

    /** When rules that are saved now delete something: early in the morning, and never within the next hours, so that a mistake can be taken back. */
    public static function morning(string $zone): CarbonImmutable
    {
        $now = CarbonImmutable::now($zone);
        $at = $now->setTime(4, 30);

        return ($at > $now->addHours(6) ? $at : $at->addDay())->setTimezone(config('app.timezone'));
    }

    public function rulesRest(): bool
    {
        // Until Tidy::settle has done what was shown, not only until the hour has come.
        return $this->rules_from !== null;
    }

    /** Why no further backup fits, or null. What the rules can take away does not count as full. */
    public function full(): ?string
    {
        $most = $this->limit('count');
        $bytes = $this->limit('space') * 1024 * 1024;
        if ($most === 0 && $bytes === 0) {
            return null;
        }
        $backups = Saved::query()->where('uuid', $this->uuid)->get(['kind', 'locked']);
        $keepsHand = ($this->keep ?? Keep::DEFAULT)['hand'] ?? true;
        $firm = $backups->filter(fn (Saved $saved): bool => $saved->locked || ($saved->kind === 'hand' && $keepsHand))->count();

        return match (true) {
            $most > 0 && $firm >= $most => 'count_full',
            $bytes > 0 && $firm === $backups->count() && $firm > 0 && $this->space() >= $bytes => 'space_full',
            default => null,
        };
    }

    /** Bytes at all places together. */
    public function space(): int
    {
        return Space::of($this->uuid);
    }
}
