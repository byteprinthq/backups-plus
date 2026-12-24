<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Node\Program;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/** The page of the owner of the panel. */
final readonly class AdminController
{
    private const int PAGE = 50;

    public function index(): JsonResponse
    {
        $counts = Saved::query()->toBase()->groupBy('place_id')->selectRaw('place_id, count(*) as n, sum(added) as added')->get()->keyBy('place_id');
        $copies = Saved::query()->toBase()->whereNotNull('second_snapshot')->groupBy('second_place_id')->selectRaw('second_place_id, count(*) as n')->pluck('n', 'second_place_id');
        $sorted = Place::query()->orderBy('sort')->orderBy('id')->get();

        $parts = Part::query()->get()->groupBy('place_id');
        $worst = fn (Place $place, string $code): ?string => ($part = $parts->get($place->id)?->first(fn (Part $part): bool => $part->$code !== null)) === null ? null : Refusal::words($part->$code);
        // The oldest one counts: a storage is checked when all of its parts are.
        $since = fn (Place $place, string $at): ?string => ($all = $parts->get($place->id)?->whereNotNull($at)) === null || $all->isEmpty() ? null : $all->min($at)->toIso8601String();
        $names = Node::query()->pluck('name', 'id');

        return new JsonResponse([
            'places' => $sorted->map(fn (Place $place): array => [
                'id' => $place->id, 'name' => $place->name, 'kind' => $place->kind, 'config' => $place->open(), 'nodes' => $place->nodes ?? [], 'eggs' => $place->eggs ?? [], 'second_id' => $place->second_id, 'active' => $place->active, 'key_kept' => $place->key_kept,
                'backups' => (int) ($counts[$place->id]->n ?? 0), 'copies' => (int) ($copies[$place->id] ?? 0), 'added' => (int) ($counts[$place->id]->added ?? 0),
                'checked_at' => $since($place, 'checked_at'), 'check' => $worst($place, 'check_code'), 'tried_at' => $since($place, 'tried_at'), 'try' => $worst($place, 'try_code'),
                'parts' => $parts->get($place->id, collect())->sortBy('number')->map(fn (Part $part): array => ['number' => $part->number, 'node' => $names->get($part->node_id), 'check' => $part->check_code === null ? null : Refusal::words($part->check_code), 'try' => $part->try_code === null ? null : Refusal::words($part->try_code)])->values()->all(),
                'checking' => Run::query()->where(['kind' => 'check', 'place_id' => $place->id])->whereIn('status', Run::BUSY)->exists(),
            ])->all(),
            'nodes' => Node::query()->orderBy('name')->get()->map(function (Node $node): array {
                $reason = Program::on($node)->whyNot('backup_exact');

                return ['id' => $node->id, 'name' => $node->name, 'trouble' => $reason === null ? null : Refusal::words($reason)];
            })->all(),
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'name'])->map(fn (Egg $egg): array => ['id' => $egg->id, 'name' => $egg->name])->all(),
            'games' => array_values((array) Options::get('games')),
            'sums' => ['servers' => Server::query()->count(), 'late' => $this->cares()->filter(fn (Care $care): bool => $care->isLate() || $care->failures > 0)->count(), 'gone' => Care::query()->whereNotNull('gone_at')->count(),
                'none' => Server::query()->whereNotIn('uuid', Care::query()->whereNotNull('good_at')->select('uuid'))->count(), 'running' => Run::query()->where('status', 'running')->count(), 'waiting' => Run::query()->where('status', 'waiting')->count()],
            'late_days' => Options::number('late_days'), 'gone_days' => Options::number('gone_days'),
        ]);
    }

    public function servers(Request $request): JsonResponse
    {
        $asked = $request->validate(['show' => 'nullable|in:all,trouble,none,gone', 'search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1']);
        $show = $asked['show'] ?? 'all';
        $gone = $show === 'gone';
        $cares = $this->cares($gone);
        $servers = Server::query()->get(['id', 'uuid', 'uuidShort', 'name', 'node_id', 'egg_id', 'owner_id', 'status'])->keyBy('uuid');
        $rows = $gone
            ? $cares->map(fn (Care $care): array => ['uuid' => $care->uuid, 'name' => $care->name, 'care' => $care, 'server' => null])->values()
            : $servers->map(fn (Server $server): array => ['uuid' => $server->uuid, 'name' => $server->name, 'care' => $cares->get($server->uuid), 'server' => $server])->values();
        $rank = fn (array $row): int => match (true) {
            $row['care']?->isLate() => 0,
            ($row['care']?->failures ?? 0) > 0 => 1,
            $row['care']?->good_at === null => 2,
            default => 3,
        };
        $rows = $rows->when($asked['search'] ?? null, fn ($rows, string $text) => $rows->filter(fn (array $row): bool => mb_stripos($row['name'], $text) !== false || str_starts_with($row['uuid'], $text)))
            ->when($show === 'trouble', fn ($rows) => $rows->filter(fn (array $row): bool => $rank($row) < 2))
            ->when($show === 'none', fn ($rows) => $rows->filter(fn (array $row): bool => $row['care']?->good_at === null))
            ->sortBy(fn (array $row): array => [$rank($row), mb_strtolower($row['name'])])->values();
        $page = (int) ($asked['page'] ?? 1);
        $here = $rows->forPage($page, self::PAGE);
        $servers->whereIn('uuid', $here->pluck('uuid')->all())->load(['node:id,name', 'user:id,username']);
        $places = Place::query()->get();
        $space = Space::all($here->pluck('uuid')->all());
        $counts = Saved::query()->toBase()->whereIn('uuid', $here->pluck('uuid')->all())->groupBy('uuid')->selectRaw('uuid, count(*) as n, sum(locked) as locked')->get()->keyBy('uuid');
        $nodes = Node::query()->pluck('name', 'id');

        return new JsonResponse([
            'total' => $rows->count(), 'pages' => max(1, (int) ceil($rows->count() / self::PAGE)),
            'servers' => $here->map(function (array $row) use ($space, $counts, $nodes, $places): array {
                $care = $row['care'];
                $server = $row['server'];

                return [
                    'uuid' => $row['uuid'], 'id' => $server?->uuidShort, 'name' => $row['name'], 'owner' => $server?->user?->username, 'node' => $server?->node->name ?? $nodes[$care?->node_id] ?? null, 'place' => $server === null ? null : Place::of($server, $places)?->name,
                    'planned' => $care?->next_at !== null, 'good_at' => $care?->good_at?->toIso8601String(), 'late' => $care?->isLate() ?? false, 'failures' => $care?->failures ?? 0,
                    'failed' => ($care?->failures ?? 0) > 0 && $care->failed_code !== null ? Refusal::words($care->failed_code) : null, 'gone_at' => $care?->gone_at?->toIso8601String(), 'suspended' => $server?->status === Server::STATUS_SUSPENDED,
                    'count' => (int) ($counts[$row['uuid']]->n ?? 0), 'locked' => (int) ($counts[$row['uuid']]->locked ?? 0), 'space' => $space[$row['uuid']] ?? 0, 'limits' => (object) ($care?->limits ?? []),
                ];
            })->values()->all(),
            'first' => ['count' => Options::number('count'), 'space' => Options::number('space'), 'hours' => Options::number('hours')],
        ]);
    }

    public function limits(Request $request, string $uuid): JsonResponse
    {
        $asked = $request->validate(['count' => 'present|nullable|integer|min:0|max:10000', 'space' => 'present|nullable|integer|min:0|max:100000000', 'hours' => 'present|nullable|integer|min:1|max:168']);
        $care = Care::of(Server::query()->where('uuid', $uuid)->firstOrFail());
        $limits = array_filter($asked, fn (mixed $value): bool => $value !== null);
        $care->update(['limits' => $limits === [] ? null : $limits]);
        // A plan that is now too often becomes as often as is allowed.
        if (($care->plan['kind'] ?? 'off') !== 'off' && Plan::hoursBetween($care->plan) < $care->limit('hours')) {
            $plan = ['kind' => 'hours', 'every' => $care->limit('hours'), 'zone' => $care->zone()];
            $care->update(['plan' => $plan, 'next_at' => Plan::next($plan, CarbonImmutable::now())]);
        }

        return new JsonResponse(['ok' => true]);
    }

    public function backup(Request $request, string $uuid): JsonResponse
    {
        $server = Server::query()->where('uuid', $uuid)->firstOrFail();
        $place = Place::of($server) ?? throw new Refusal('no_place');
        Run::add('backup', $server->uuid, $server->node_id, ['kind' => 'hand', 'note' => null], $request->user(), $place->id);

        return new JsonResponse(['ok' => true], 202);
    }

    /** Backups of a server that was deleted. */
    public function forget(Request $request, string $uuid): JsonResponse
    {
        $care = Care::query()->whereNotNull('gone_at')->findOrFail($uuid);
        $backups = Saved::query()->where('uuid', $uuid)->get();
        if ($backups->isEmpty()) {
            $care->delete();
        } else {
            Saved::query()->where('uuid', $uuid)->update(['locked' => false, 'found' => false]);
            // The list keeps the server until they are really gone; the hourly work then takes it away.
            Tidy::forget($backups, $care->node_id, $request->user());
        }

        return new JsonResponse(['ok' => true], 202);
    }

    /** Makes a place or changes one. Nothing is saved before it was tried from the nodes that use it. */
    public function store(Request $request, ?int $place = null): JsonResponse
    {
        $old = $place === null ? null : Place::query()->findOrFail($place);
        $kind = $old?->kind ?? $request->string('kind')->toString();
        $asked = $request->validate([
            'name' => 'required|string|max:80', 'kind' => [$old === null ? 'required' : 'nullable', 'in:local,s3,sftp'], 'active' => 'required|boolean',
            'nodes' => 'present|array', 'nodes.*' => 'integer|exists:nodes,id', 'eggs' => 'present|array', 'eggs.*' => 'integer|exists:eggs,id',
            'second_id' => ['present', 'nullable', 'integer', 'exists:bakplus_places,id', 'not_in:'.($place ?? 0)],
            // A key of before, to find old backups again.
            'encryption' => 'nullable|string|min:8|max:500', 'dumps' => 'nullable|string|min:8|max:500',
            ...match ($kind) {
                's3' => ['config.address' => 'required|string|max:500|regex:#^https?://[^/?\#\s]+/[^?\#\s]+$#', 'config.own_network' => 'nullable|boolean', 'config.region' => 'nullable|string|max:100', 'config.key' => [$old === null ? 'required' : 'nullable', 'string', 'max:500'], 'config.secret' => [$old === null ? 'required' : 'nullable', 'string', 'max:500'], 'config.in_path' => 'required|boolean'],
                'sftp' => ['config.host' => 'required|string|max:253|regex:/^[^\s\/]+$/', 'config.port' => 'required|integer|min:1|max:65535', 'config.user' => 'required|string|max:200', 'config.folder' => 'required|string|max:500', 'config.password' => 'nullable|string|max:500', 'config.key' => 'nullable|string|max:20000', 'config.passphrase' => 'nullable|string|max:500', 'config.host_key' => 'nullable|string|max:200|starts_with:SHA256:'],
                default => ['config.folder' => 'required|string|max:60|regex:/^[a-z0-9-]+$/'],
            },
        ]);
        $config = array_filter($asked['config'], fn (mixed $value): bool => $value !== null && $value !== '');
        if ($old !== null) {
            // Secrets are not shown again, so an empty one means: as before. Never for another machine, or somebody could have them sent there.
            $same = array_all(['address', 'host', 'port', 'user'], fn (string $what): bool => ($old->config[$what] ?? null) == ($config[$what] ?? null));
            foreach (Place::SECRET as $secret) {
                if (! in_array($secret, ['encryption', 'dumps'], true) && ! isset($config[$secret]) && isset($old->config[$secret])) {
                    if (! $same) {
                        throw new Refusal('secret_again');
                    }
                    // A new password replaces an old key and the other way round.
                    if ($kind !== 'sftp' || ! (isset($asked['config']['password']) || isset($asked['config']['key']))) {
                        $config[$secret] = $old->config[$secret];
                    }
                }
            }
            $changed = array_any(['address', 'host', 'folder'], fn (string $what): bool => ($old->config[$what] ?? null) !== ($config[$what] ?? null));
            if ($changed && Saved::query()->where('place_id', $old->id)->orWhere('second_place_id', $old->id)->exists()) {
                throw new Refusal('place_used');
            }
        }
        if ($kind === 'sftp' && ! isset($config['password']) && ! isset($config['key'])) {
            throw new Refusal('sftp_sign_in');
        }
        // Without https everybody on the way can read the sign-in.
        if ($kind === 's3' && str_starts_with($config['address'], 'http://') && ! ($config['own_network'] ?? false)) {
            throw new Refusal('needs_https');
        }
        $second = Place::query()->find($asked['second_id']);
        if ($second !== null && $second->second_id !== null && $second->second_id === $old?->id) {
            throw new Refusal('second_circle');
        }
        $given = $old === null ? ($asked['encryption'] ?? null) : null;
        $config['encryption'] = $old?->config['encryption'] ?? $given ?? Place::newKey();
        if (($dumps = $old?->config['dumps'] ?? ($given === null ? null : $asked['dumps'] ?? null)) !== null) {
            $config['dumps'] = $dumps;
        }
        $new = $old ?? new Place(['kind' => $kind, 'sort' => (int) Place::query()->max('sort') + 1]);
        $twin = Place::query()->where('kind', $kind)->when($old, fn ($query, Place $old) => $query->whereKeyNot($old->id))->get()->first(fn (Place $one): bool => self::spot($one->config) === self::spot($config));
        if ($twin !== null) {
            throw new Refusal('place_twice', ['name' => $twin->name]);
        }
        $new->fill(['name' => $asked['name'], 'config' => $config, 'nodes' => array_map(intval(...), $asked['nodes']) ?: null, 'eggs' => array_map(intval(...), $asked['eggs']) ?: null, 'second_id' => $asked['second_id'], 'active' => $asked['active']]);
        $new->key_kept = $given !== null || $old?->key_kept === true;
        if (! $new->active) {
            $new->save();

            return new JsonResponse(['id' => $new->id, 'nodes' => [], 'sheet' => $old === null && $given === null ? $new->sheet() : null], $old === null ? 201 : 200);
        }

        return $this->trial(['kind' => 'save', 'id' => $old?->id, 'place' => $new->only(['name', 'kind', 'config', 'nodes', 'eggs', 'second_id', 'active', 'key_kept', 'sort']), 'given' => $given !== null], $new, $request);
    }

    /** Asking storages takes a while, so the queue does it. @param array<string, mixed> $about */
    private function trial(array $about, Place $place, Request $request): JsonResponse
    {
        return new JsonResponse(['trial' => Trial::start($about, $place, $request->user())], 202);
    }

    public function look(Request $request, string $trial): JsonResponse
    {
        return new JsonResponse(Trial::look($trial, $request->user()));
    }

    public function kept(int $place): JsonResponse
    {
        Place::query()->findOrFail($place)->update(['key_kept' => true]);

        return new JsonResponse(['ok' => true]);
    }

    public function test(Request $request, int $place): JsonResponse
    {
        return $this->trial(['kind' => 'test', 'id' => $place], Place::query()->findOrFail($place), $request);
    }

    public function check(int $place): JsonResponse
    {
        if (TickCommand::checkPlace(Place::query()->findOrFail($place)) === 0) {
            throw new Refusal('nothing_to_check');
        }

        return new JsonResponse(['ok' => true], 202);
    }

    /** The place leaves the list. What lies there stays, and is found again with the key. Copies at a second one take over. */
    public function remove(int $place): JsonResponse
    {
        $place = Place::query()->findOrFail($place);
        if (Run::query()->where('place_id', $place->id)->whereIn('status', Run::BUSY)->exists()) {
            throw new Refusal('place_busy');
        }
        DB::transaction(function () use ($place): void {
            Saved::query()->where('place_id', $place->id)->whereNotNull('second_snapshot')->get()->each->promote();
            Saved::query()->where('place_id', $place->id)->delete();
            Saved::query()->where('second_place_id', $place->id)->update(['second_place_id' => null, 'second_part_id' => null, 'second_snapshot' => null, 'second_code' => null]);
            Place::query()->where('second_id', $place->id)->update(['second_id' => null]);
            DB::table('bakplus_space')->whereIn('part_id', Part::query()->where('place_id', $place->id)->select('id'))->delete();
            Part::query()->where('place_id', $place->id)->delete();
            $place->delete();
        });

        return new JsonResponse(null, 204);
    }

    /** Everybody who has backups at this place, also from a panel that is no more. */
    public function found(Request $request, int $place): JsonResponse
    {
        return $this->trial(['kind' => 'found', 'id' => $place], Place::query()->findOrFail($place), $request);
    }

    /** Gives the backups of one server, usually a deleted one, to another. */
    public function hand(Request $request, int $place): JsonResponse
    {
        $asked = $request->validate(['host' => 'required|uuid', 'part' => 'required|integer', 'server' => 'required|uuid|exists:servers,uuid']);
        $part = Part::query()->where('place_id', $place)->findOrFail($asked['part']);
        $server = Server::query()->where('uuid', $asked['server'])->firstOrFail();
        $spot = ['host' => $asked['host'], 'part_id' => $part->id];
        $owner = Saved::query()->where($spot)->value('uuid') ?? $asked['host'];
        if ($owner !== $server->uuid && Server::query()->where('uuid', $owner)->exists()) {
            throw new Refusal('still_owned');
        }
        if (Run::query()->whereIn('uuid', [$owner, $server->uuid])->whereIn('status', Run::BUSY)->exists()) {
            throw new Refusal('already', [], 409);
        }
        $there = $part->program($asked['host'])->backups($part->address());
        Saved::query()->where($spot)->update(['uuid' => $server->uuid]);
        Saved::compare($server->uuid, $asked['host'], $part, $there);
        TickCommand::known($server);

        return new JsonResponse(['count' => count($there)]);
    }

    public function order(Request $request): JsonResponse
    {
        $asked = $request->validate(['ids' => 'required|array|max:200', 'ids.*' => 'integer']);
        foreach (array_values($asked['ids']) as $sort => $id) {
            Place::query()->whereKey($id)->update(['sort' => $sort]);
        }

        return new JsonResponse(['ok' => true]);
    }

    /** What a game is told before and after, for eggs nobody knows or that need something else. */
    public function games(Request $request): JsonResponse
    {
        $asked = $request->validate([
            'games' => 'present|array|max:100', 'games.*.eggs' => 'required|array|min:1', 'games.*.eggs.*' => 'integer|exists:eggs,id', 'games.*.before' => 'present|array|max:10', 'games.*.before.*' => 'required|string|max:200|not_regex:/[\r\n]/',
            'games.*.wait' => 'nullable|string|max:200', 'games.*.after' => 'present|array|max:10', 'games.*.after.*' => 'required|string|max:200|not_regex:/[\r\n]/',
        ]);
        Extensions::settings('backups-plus')->setMany(['games' => array_values($asked['games'])]);

        return new JsonResponse(['ok' => true]);
    }

    /** @return \Illuminate\Support\Collection<string, Care> */
    private function cares(bool $gone = false): \Illuminate\Support\Collection
    {
        return Care::query()->when($gone, fn ($query) => $query->whereNotNull('gone_at'), fn ($query) => $query->whereNull('gone_at'))->get()->keyBy('uuid');
    }

    /** @param array<string, mixed> $config */
    private static function spot(array $config): string
    {
        return mb_strtolower(implode(' ', [$config['address'] ?? '', $config['host'] ?? '', $config['port'] ?? '', rtrim((string) ($config['folder'] ?? ''), '/')]));
    }
}
