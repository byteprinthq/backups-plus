<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Nodes\NodeJwt;

/** The page of one server. */
final readonly class ServerController
{
    /** Seconds the node may look into a backup while somebody waits. */
    private const int LOOK = 25;

    /** The first storage, when a second one has the same backup. */
    private const int FIRST_LOOK = 15;

    private const int LISTED = 500;

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'view');
        $care = Care::of($server);
        $does = array_any(['make', 'restore', 'plan'], fn (string $what): bool => Guard::can($user, $server, $what));
        $place = Place::of($server);
        $reason = $place === null ? 'no_place' : Program::of($server)->whyNot('backup_exact');
        $backups = Saved::query()->where('uuid', $server->uuid)->orderByDesc('made_at')->orderByDesc('id')->limit(self::LISTED)->get();
        $places = Place::query()->get()->keyBy('id');
        $parts = Part::query()->get()->keyBy('id');
        $leaving = Tidy::leaving($server->uuid);
        $runs = Run::query()->where('uuid', $server->uuid)->where(fn ($query) => $query->whereIn('status', Run::BUSY)->orWhere('ended_at', '>', now()->subDay()))->orderByDesc('id')->limit(20)->get();
        // Only the last try of a kind says how it stands: a failure is over when a later one went well or failed too.
        $last = $runs->whereIn('status', ['done', 'failed'])->unique('kind')->pluck('id');
        // What was brought back over files is over with the next one as well; a folder beside them is still there.
        $runs = $runs->reject(fn (Run $run): bool => ! $last->contains($run->id) && ($run->status === 'failed' || ($run->status === 'done' && $run->kind === 'restore' && $run->data['how'] !== 'beside')))->values();

        return new JsonResponse([
            'trouble' => $reason === null ? null : ['code' => $reason, 'message' => Refusal::words($reason)],
            'place' => $place === null ? null : ['name' => $place->name, 'kind' => $place->kind, 'second' => $place->second()?->only(['name', 'kind'])],
            'node' => $server->node->name,
            'care' => [
                'plan' => $care->plan, 'keep' => $care->keep ?? Keep::DEFAULT, 'ignored' => $care->ignored, 'databases' => $care->databases, 'next_at' => $care->next_at?->toIso8601String(),
                'rules_from' => $care->rulesRest() ? $care->rules_from->toIso8601String() : null, 'goes' => $care->rulesRest() ? $care->goes ?? [] : [], 'good_at' => $care->good_at?->toIso8601String(), 'failures' => $care->failures, 'failed' => $care->failures > 0 && $care->failed_code !== null ? ($does ? Refusal::words($care->failed_code) : '') : null, 'late' => $care->isLate(),
            ],
            'limits' => ['count' => $care->limit('count'), 'space' => $care->limit('space') * 1024 * 1024, 'hours' => $care->limit('hours')],
            'space' => $care->space(),
            'full' => ($full = $care->full()) === null ? null : Refusal::words($full),
            'count' => Saved::query()->where('uuid', $server->uuid)->count(),
            'found' => Saved::query()->where(['uuid' => $server->uuid, 'found' => true])->count(),
            'databases' => $server->databases()->count(),
            'game' => Game::commands($server) !== null,
            'backups' => $backups->map(fn (Saved $saved): array => $this->show($saved, $server, $places, $parts, $leaving))->all(),
            // Why something failed is for those who can do something about it.
            'runs' => $runs->map(fn (Run $run): array => $does ? $this->run($run) : ['message' => null, 'remarks' => [], 'not_held' => null, 'now' => null] + $this->run($run))->all(),
            'may' => array_combine($all = ['panel', 'files', 'make', 'restore', 'exact', 'stop', 'start', 'databases', 'delete', 'download', 'plan'], array_map(fn (string $what): bool => Guard::can($user, $server, $what), $all)),
        ]);
    }

    public function make(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'make');
        $asked = $request->validate(['note' => 'nullable|string|max:200']);
        $care = Care::of($server);
        $place = Place::of($server) ?? throw new Refusal('no_place');
        if (($reason = Program::of($server)->whyNot('backup_exact')) !== null) {
            throw new Trouble($reason);
        }
        if (($full = $care->full()) !== null) {
            throw new Refusal($full);
        }
        $run = Run::add('backup', $server->uuid, $server->node_id, ['kind' => 'hand', 'note' => trim((string) ($asked['note'] ?? '')) ?: null], $request->user(), $place->id);

        return new JsonResponse(['run' => $this->run($run)], 202);
    }

    public function update(Request $request, Server $server, int $backup): JsonResponse
    {
        $asked = $request->validate(['locked' => 'sometimes|boolean', 'note' => 'sometimes|nullable|string|max:200']);
        $saved = $this->find($server, $backup);
        // Taking a lock off makes it possible to delete, so it needs that right.
        Guard::let($request->user(), $server, ($asked['locked'] ?? true) ? 'make' : 'delete');
        if (($asked['locked'] ?? false) && in_array($saved->id, Tidy::leaving($server->uuid), true)) {
            throw new Refusal('leaving');
        }
        // Whoever locks or unlocks one that was found again has decided about it.
        $saved->update($asked + (array_key_exists('locked', $asked) ? ['found' => false] : []));
        if (array_key_exists('locked', $asked)) {
            Run::add('mark', $server->uuid, $server->node_id, ['backup' => $saved->id], null, $saved->place_id);
            Activity::event('backups-plus:'.($asked['locked'] ? 'locked' : 'unlocked'))->property(['date' => $saved->made_at->toDateTimeString()])->log();
        }

        return new JsonResponse(['ok' => true]);
    }

    public function destroy(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'delete');
        $asked = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer']);
        $backups = Saved::query()->where('uuid', $server->uuid)->whereIn('id', $asked['ids'])->get();
        abort_if($backups->isEmpty(), 404);
        if ($backups->contains(fn (Saved $saved): bool => $saved->locked && ! $saved->found)) {
            throw new Refusal('locked');
        }
        // Somebody may be bringing one of them back right now.
        if (Run::query()->whereIn('kind', ['restore', 'download'])->whereIn('status', Run::BUSY)->get()->contains(fn (Run $run): bool => $backups->contains('id', $run->data['backup']))) {
            throw new Refusal('in_use');
        }
        Saved::query()->whereIn('id', $backups->pluck('id'))->where('found', true)->update(['locked' => false, 'found' => false]);
        Tidy::forget($backups, $server->node_id, $request->user());
        Activity::event('backups-plus:deleted')->property(['count' => $backups->count(), 'dates' => $backups->take(10)->map(fn (Saved $saved): string => $saved->made_at->toDateTimeString())->implode(', ')])->log();

        return new JsonResponse(['ok' => true], 202);
    }

    /** Backups that were found again at a storage: the rules may have them from now on. */
    public function release(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'delete');
        $count = Saved::query()->where(['uuid' => $server->uuid, 'found' => true])->update(['locked' => false, 'found' => false]);
        $care = Care::of($server);
        $care->update(['rules_from' => $care->rules_from ?? Care::morning($care->zone()), 'goes' => array_values(array_unique([...$care->goes ?? [], ...array_keys($care->sort(null, null, Care::morning($care->zone()))['go'])]))]);
        Activity::event('backups-plus:released')->property(['count' => $count])->log();

        return new JsonResponse(['ok' => true]);
    }

    public function files(Request $request, Server $server, int $backup): JsonResponse
    {
        Guard::let($request->user(), $server, 'files');
        $asked = $request->validate(['folder' => 'nullable|string|max:4000', 'second' => 'nullable|boolean']);
        $saved = $this->find($server, $backup);
        $folder = self::path($asked['folder'] ?? '');
        $second = $request->boolean('second');
        // Both looks together have to end before the web server gives up after 60 seconds.
        $other = ! $second && $saved->second_snapshot !== null;
        $seconds = $other ? self::FIRST_LOOK : self::LOOK;
        $began = microtime(true);
        try {
            $found = self::oneLook($request, fn (): array => $this->list($server, $saved, $folder, $second, $seconds));
        } catch (Trouble $trouble) {
            // The first place does not answer: the second one has the same. With a storage that never answers the program may stay
            // silent for longer than we wait; a program that is away says so at once.
            $slow = $trouble->reason === 'silent' && microtime(true) - $began >= $seconds;
            if (! $other || ! $slow && ! in_array($trouble->reason, Place::GONE, true)) {
                throw $trouble;
            }
            $second = true;
            $found = self::oneLook($request, fn (): array => $this->list($server, $saved, $folder, true, self::LOOK));
        }
        $items = array_values(array_filter($found['items'], fn (array $item): bool => $folder !== '' || $item['name'] !== Files::HOME));

        return new JsonResponse(['items' => $items, 'more' => $found['more'], 'second' => $second]);
    }

    public function compare(Request $request, Server $server, int $backup): JsonResponse
    {
        Guard::let($request->user(), $server, 'files');
        $asked = $request->validate(['with' => 'required|integer']);
        [$old, $new] = collect([$this->find($server, $backup), $this->find($server, (int) $asked['with'])])->sortBy('made_at')->values()->all();
        if ($old->id === $new->id) {
            throw new Refusal('same_backup');
        }
        [$from, $to] = [$old->source(null), $new->source(null)];
        if ($from['part']->id !== $to['part']->id || $old->host !== $new->host) {
            throw new Refusal('two_places');
        }
        $found = self::oneLook($request, fn (): array => $from['part']->program($old->host, $server)->compareBackups($from['part']->address(), $from['snapshot'], $to['snapshot'], null, self::LOOK));
        $found['changes'] = array_values(array_filter($found['changes'], fn (array $one): bool => ! str_starts_with(ltrim((string) $one[0], '/').'/', Files::HOME.'/')));

        return new JsonResponse(['old' => $old->id, 'new' => $new->id] + $found);
    }

    /** Brings back into this server, or into another one of the same person. */
    public function restore(Request $request, Server $server, int $backup): JsonResponse
    {
        $asked = $request->validate([
            'paths' => 'present|array|max:500', 'paths.*' => 'required|string|max:4000', 'how' => 'required|in:beside,over,newer,exact', 'stop' => 'required|boolean', 'start' => 'required|boolean', 'safety' => 'required|boolean',
            'databases' => 'present|array|max:100', 'databases.*' => 'string|max:200', 'second' => 'nullable|boolean', 'server' => 'nullable|uuid',
        ]);
        $user = $request->user();
        $target = $server;
        if (isset($asked['server']) && $asked['server'] !== $server->uuid) {
            // Its files become readable there, so it is a download from here and a restore over there.
            Guard::let($user, $server, 'download');
            $target = Server::query()->where('uuid', $asked['server'])->first();
            abort_if($target === null || ! Guard::can($user, $target, 'view'), 404);
            $target->validateCurrentState();
        }
        Guard::let($user, $target, 'restore');
        $saved = $this->find($server, $backup);
        $paths = array_values(array_unique(array_map(self::path(...), $asked['paths'])));
        if (in_array('', $paths, true) || ($asked['how'] === 'exact' && $paths !== [])) {
            throw new Refusal('path');
        }
        $beside = $asked['how'] === 'beside';
        if ($asked['how'] === 'exact') {
            Guard::let($user, $target, 'exact');
        }
        // Everything over a running game would be written over by the game right away.
        $stop = ! $beside && ($paths === [] || $asked['stop'] || $asked['databases'] !== []);
        if ($stop && (new Game($target))->isRunning()) {
            Guard::let($user, $target, 'stop');
            if ($asked['start']) {
                Guard::let($user, $target, 'start');
            }
        }
        $databases = $target->is($server) && ! $beside ? array_values(array_intersect($asked['databases'], array_column($saved->databases ?? [], 'name'))) : [];
        if ($databases !== []) {
            Guard::let($user, $target, 'databases');
        }
        // A database is written over from its first table on, so there is always a way back.
        $safety = ! $beside && ($asked['safety'] || $databases !== []);
        if (! $beside && ! $safety && $paths === [] && ! $user->can('file.delete', $target)) {
            // Without a way back only for those who could delete everything anyway.
            Guard::let($user, $target, 'exact');
        }
        // Can it be reached from there at all? Better now than in the middle.
        $saved->source($target, $request->boolean('second'));
        $run = Run::add('restore', $target->uuid, $target->node_id, [
            'backup' => $saved->id, 'made' => $saved->made_at->toIso8601String(), 'paths' => $paths, 'how' => $asked['how'], 'stop' => $stop, 'start' => $asked['start'], 'safety' => $safety, 'databases_back' => $databases, 'second' => $request->boolean('second'),
            'to' => $beside ? 'restored-'.$saved->made_at->setTimezone(Care::of($server)->zone())->format('Y-m-d-Hi').'-'.now()->format('His') : null, 'note' => null,
        ], $user, $saved->place_id);

        return new JsonResponse(['run' => $this->run($run), 'server' => $target->is($server) ? null : ['id' => $target->uuidShort, 'name' => $target->name]], 202);
    }

    /** The person has seen which files would be lost for good, and wants it all the same. The node compares once more: these and no others. */
    public function anyway(Request $request, Server $server, int $run): JsonResponse
    {
        $user = $request->user();
        $run = Run::query()->where(['uuid' => $server->uuid, 'kind' => 'restore', 'status' => 'failed', 'code' => 'not_held'])->findOrFail($run);
        Guard::let($user, $server, 'restore', 'exact', ...($run->data['databases_back'] !== [] ? ['databases'] : []));
        $server->validateCurrentState();
        $wish = array_intersect_key($run->data, array_flip(['backup', 'made', 'paths', 'how', 'stop', 'start', 'safety', 'databases_back', 'second', 'to', 'note']));
        $saved = Saved::query()->findOrFail($wish['backup']);
        if ($saved->uuid !== $server->uuid) {
            $from = Server::query()->where('uuid', $saved->uuid)->first();
            abort_if($from === null || ! Guard::can($user, $from, 'download'), 404);
        }
        if ($wish['stop'] && (new Game($server))->isRunning()) {
            Guard::let($user, $server, 'stop');
        }
        $again = Run::add('restore', $server->uuid, $server->node_id, $wish + ['let_go' => $run->data['not_held']['sum']], $user, $saved->place_id);
        Activity::event('backups-plus:let_go')->property(['count' => $run->data['not_held']['count'], 'files' => implode(', ', array_slice($run->data['not_held']['files'], 0, 20))])->log();

        return new JsonResponse(['run' => $this->run($again)], 202);
    }

    public function pack(Request $request, Server $server, int $backup): JsonResponse
    {
        Guard::let($request->user(), $server, 'download');
        $asked = $request->validate(['path' => 'present|nullable|string|max:4000', 'folder' => 'required|boolean', 'second' => 'nullable|boolean']);
        $saved = $this->find($server, $backup);
        $path = self::path($asked['path'] ?? '');
        $saved->source($server, $request->boolean('second'));
        $name = $path === '' ? 'backup-'.$saved->made_at->format('Y-m-d-Hi') : basename($path);
        $name = trim((string) preg_replace('/[^\p{L}\p{N}_. -]/u', '_', $name)).($asked['folder'] ? '.zip' : '');
        $run = Run::add('download', $server->uuid, $server->node_id, ['backup' => $saved->id, 'path' => $path, 'name' => mb_substr($name, -120), 'second' => $request->boolean('second')], $request->user(), $saved->place_id);

        return new JsonResponse(['run' => $this->run($run)], 202);
    }

    /** The address of a packed file: straight from the node, for a quarter of an hour. */
    public function link(Request $request, Server $server, int $run, NodeJwt $jwt): JsonResponse
    {
        Guard::let($request->user(), $server, 'download');
        $run = Run::query()->where(['uuid' => $server->uuid, 'kind' => 'download', 'status' => 'done'])->findOrFail($run);
        // Somebody else may have been allowed more than this person.
        abort_unless($run->user_id === $request->user()->id, 404);
        if ($run->step === 'tidied' || (new Files($server))->stat((string) $run->data['file']) === null) {
            throw new Refusal('file_gone');
        }
        $token = $jwt->issue($server->node, JwtScope::FileDownload, identifiedBy: $request->user()->id.$server->uuid, expiresAt: CarbonImmutable::now()->addMinutes(15), user: $request->user(), claims: ['file_path' => '/'.$run->data['file'], 'server_uuid' => $server->uuid]);
        Activity::event('backups-plus:downloaded')->property('what', $run->data['path'] === '' ? '/' : $run->data['path'])->log();

        return new JsonResponse(['url' => sprintf('%s/download/file?token=%s', $server->node->getConnectionAddress(), $token->toString())]);
    }

    public function stop(Request $request, Server $server, int $run): JsonResponse
    {
        $run = Run::query()->where('uuid', $server->uuid)->whereIn('status', Run::BUSY)->findOrFail($run);
        abort_unless(in_array($run->kind, ['backup', 'restore', 'download'], true), 422);
        Guard::let($request->user(), $server, ['backup' => 'make', 'restore' => 'restore', 'download' => 'download'][$run->kind]);
        $run->status === 'waiting' ? $run->update(['status' => 'stopped', 'code' => 'stopped', 'ended_at' => CarbonImmutable::now()]) : $run->update(['stopping' => true]);

        return new JsonResponse(['run' => $this->run($run->refresh())]);
    }

    public function plan(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'plan');
        $care = Care::of($server);
        [$plan, $keep] = $this->rules($request, $care);
        $asked = $request->validate(['ignored' => 'nullable|string|max:20000', 'databases' => 'required|boolean']);
        $old = $care->keep ?? Keep::DEFAULT;
        $from = Care::morning($plan['zone']);
        $goes = array_keys($care->sort($keep, $plan['zone'], $from)['go']);
        $same = $keep == $old && $plan['zone'] === $care->zone();
        if (! $same && (Keep::isHarder($keep, $old) || array_diff($goes, array_keys($care->sort()['go'])) !== [])) {
            // Rules that take more away are a way of deleting.
            abort_unless(Guard::can($request->user(), $server, 'delete'), 403, Refusal::words('rules_need_delete'));
        }
        if (! $same && $goes !== []) {
            $seen = $request->validate(['goes' => 'nullable|array|max:10000', 'goes.*' => 'integer'])['goes'] ?? [];
            if (array_diff($goes, $seen) !== []) {
                return new JsonResponse(['message' => Refusal::words('rules_ask'), 'code' => 'rules_ask', 'from' => $from->toIso8601String(), 'goes' => Saved::query()->whereIn('id', $goes)->orderByDesc('made_at')->get()->map(fn (Saved $saved): array => ['id' => $saved->id, 'at' => $saved->made_at->toIso8601String(), 'note' => $saved->note])->all()], 409);
            }
        }
        $care->update(['rules_from' => $same ? $care->rules_from : ($goes === [] ? null : $from), 'goes' => $same ? $care->goes : ($goes ?: null), 'plan' => $plan, 'keep' => $keep, 'next_at' => Plan::next($plan, CarbonImmutable::now()), 'ignored' => trim((string) ($asked['ignored'] ?? '')) ?: null, 'databases' => $asked['databases']]);
        Activity::event('backups-plus:planned')->property(['plan' => $plan['kind']])->log();

        return new JsonResponse(['ok' => true]);
    }

    /** What rules would do that are not saved yet. */
    public function preview(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'plan');
        $care = Care::of($server);
        [$plan, $keep] = $this->rules($request, $care);
        $next = [];
        $at = CarbonImmutable::now();
        while (count($next) < 3 && ($at = Plan::next($plan, $at)) !== null) {
            $next[] = $at->toIso8601String();
        }
        $from = Care::morning($plan['zone']);
        $sorted = $care->sort($keep, $plan['zone'], $from);
        $show = fn (Saved $saved): array => ['id' => $saved->id, 'at' => $saved->made_at->toIso8601String(), 'note' => $saved->note, 'why' => $sorted['stay'][$saved->id] ?? null, 'gone' => $sorted['go'][$saved->id] ?? null];

        return new JsonResponse(['next' => $next, 'from' => $from->toIso8601String(), 'backups' => Saved::query()->where('uuid', $server->uuid)->orderByDesc('made_at')->orderByDesc('id')->get()->map($show)->all()]);
    }

    /** Files can only be brought back when the server has run once. Asked before, so that nobody waits for a refusal. */
    public function ready(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'view');
        $target = $server;
        if (($uuid = $request->validate(['server' => 'nullable|uuid'])['server'] ?? null) !== null) {
            $target = Server::query()->where('uuid', $uuid)->first();
            abort_if($target === null || ! Guard::can($request->user(), $target, 'view'), 404);
        }

        return new JsonResponse(['message' => Program::of($target)->isReady() ? null : Refusal::words('not_ours')]);
    }

    /** Other servers of this person that a backup can be brought to. */
    public function targets(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'download');
        $asked = $request->validate(['search' => 'nullable|string|max:100']);
        $servers = ($user->root_admin ? Server::query() : $user->accessibleServers())->with('node')->where('servers.id', '!=', $server->id)->whereNull('servers.status')
            ->when($asked['search'] ?? null, fn ($query, string $text) => $query->where('servers.name', 'like', '%'.addcslashes($text, '%_\\').'%'))->orderBy('servers.name')->limit(50)->get();

        return new JsonResponse(['servers' => $servers->filter(fn (Server $one): bool => Guard::can($user, $one, 'restore'))->map(fn (Server $one): array => ['uuid' => $one->uuid, 'name' => $one->name, 'node' => $one->node->name])->values()->all()]);
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    private function rules(Request $request, Care $care): array
    {
        $asked = $request->validate([
            'plan.kind' => 'required|in:'.implode(',', Plan::KINDS), 'plan.every' => 'required_if:plan.kind,hours|integer|min:1|max:168', 'plan.at' => ['required_if:plan.kind,daily,weekly', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'plan.days' => 'required_if:plan.kind,weekly|array|min:1|max:7', 'plan.days.*' => 'integer|min:1|max:7', 'plan.zone' => 'required|timezone:all_with_bc',
            'keep.days' => 'required|integer|min:0|max:366', 'keep.weeks' => 'required|integer|min:0|max:520', 'keep.months' => 'required|integer|min:0|max:240', 'keep.hand' => 'required|boolean',
        ], ['keep.*' => Refusal::words('whole_number')]);
        $plan = $asked['plan'];
        $plan = array_intersect_key($plan, array_flip(['kind', 'zone', ...['off' => [], 'hours' => ['every'], 'daily' => ['at'], 'weekly' => ['at', 'days']][$plan['kind']]]));
        if ($plan['kind'] !== 'off' && Plan::hoursBetween($plan) < $care->limit('hours')) {
            throw new Refusal('too_often', ['hours' => $care->limit('hours')]);
        }

        return [$plan, $asked['keep']];
    }

    /** Looking into a backup keeps the node busy, so everybody has one look at a time, and a short one. */
    private static function oneLook(Request $request, callable $look): array
    {
        $lock = Cache::lock("bakplus:look:{$request->user()->id}", self::LOOK + 10);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new Refusal('one_look', [], 429);
        }
        try {
            return $look();
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed> */
    private function list(Server $server, Saved $saved, string $folder, bool $second, int $seconds): array
    {
        // Read where it was made: a moved server is no reason to give its new node the key of the old one.
        ['part' => $part, 'snapshot' => $snapshot] = $saved->source(null, $second);

        return $part->program($saved->host, $server)->backupFiles($part->address(), $snapshot, $folder, null, $seconds);
    }

    private function find(Server $server, int $backup): Saved
    {
        return Saved::query()->where('uuid', $server->uuid)->findOrFail($backup);
    }

    /** A path below the folder of the server, and not our own folder: the databases in it have rights of their own. */
    private static function path(string $path): string
    {
        $parts = array_values(array_filter(explode('/', $path), fn (string $part): bool => $part !== ''));
        if (array_intersect($parts, ['.', '..']) !== [] || str_contains($path, "\0") || ($parts[0] ?? '') === Files::HOME) {
            throw new Refusal('path');
        }

        return implode('/', $parts);
    }

    /** @return array<string, mixed> */
    private function show(Saved $saved, Server $server, mixed $places, mixed $parts, array $leaving): array
    {
        $part = $parts->get($saved->part_id);
        $place = $places->get($saved->place_id);

        return [
            'id' => $saved->id, 'at' => $saved->made_at->toIso8601String(), 'kind' => $saved->kind, 'note' => $saved->note, 'by' => $saved->person, 'files' => $saved->files, 'size' => $saved->size, 'added' => $saved->added,
            'databases' => array_column($saved->databases ?? [], 'name'), 'incomplete' => ! $saved->whole,
            'lacks' => $saved->lacks === null ? null : ['databases' => array_map(fn (string $name, string $code): array => ['name' => $name, 'why' => Refusal::words($code)], array_keys($saved->lacks['databases']), array_values($saved->lacks['databases']))] + $saved->lacks,
            'skipped' => $saved->skipped ?? [], 'found' => $saved->found, 'remarks' => array_map(Refusal::words(...), $saved->remarks ?? []),
            'locked' => $saved->locked, 'leaving' => in_array($saved->id, $leaving, true), 'missing' => $saved->missing_at !== null, 'place' => $place?->name,
            'away' => $place === null || ($place->isLocal() && $part?->node_id !== $server->node_id),
            'second' => $saved->second_place_id === null ? null : ['name' => $places->get($saved->second_place_id)?->name, 'there' => $saved->second_snapshot !== null, 'message' => $saved->second_code === null ? null : Refusal::words($saved->second_code)],
            'other' => $saved->host !== $server->uuid,
        ];
    }

    /** @return array<string, mixed> */
    private function run(Run $run): array
    {
        $data = $run->data;

        return [
            'id' => $run->id, 'kind' => $run->kind, 'status' => $run->status, 'step' => $run->step, 'percent' => $run->percent, 'now' => $run->now === null || str_starts_with($run->now, Files::HOME) ? null : $run->now, 'stopping' => $run->stopping,
            'retry' => $run->status === 'running' && isset($data['retry']) ? ['try' => $data['retry']['try'], 'of' => $data['retry']['of'], 'message' => Refusal::words($data['retry']['code'])] : null,
            'message' => $run->code === null ? null : Refusal::words($run->code), 'remarks' => array_map(Refusal::words(...), $data['remarks'] ?? []), 'not_held' => $run->code === 'not_held' ? array_diff_key($data['not_held'] ?? [], ['sum' => 0]) : null, 'not_back' => $data['not_back'] ?? [], 'safety_at' => $run->kind === 'restore' && isset($data['saved']) ? Saved::query()->find($data['saved'])?->made_at->toIso8601String() : null,
            'note' => $data['note'] ?? null, 'to' => $data['to'] ?? null, 'name' => $data['name'] ?? null, 'made' => $data['made'] ?? null, 'how' => $data['how'] ?? null, 'count' => $data['count'] ?? null,
            'result' => array_intersect_key($data['result'] ?? [], array_flip(['files', 'size', 'same', 'deleted'])), 'user' => $run->user_id,
            'started' => $run->created_at->toIso8601String(), 'ended' => $run->ended_at?->toIso8601String(),
        ];
    }
}
