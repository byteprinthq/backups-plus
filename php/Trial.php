<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/**
 * Questions of the owner to a storage: does it work from every node, and what lies there? Each may take most of a minute, so the queue
 * asks them one after the other and the page looks how far it is. Kept encrypted for a quarter of an hour, because of the secrets in it.
 */
final class Trial
{
    private const int KEPT = 900;

    /** A storage of before is looked through until so many numbers in a row are empty. */
    private const int EMPTY = 5;

    private const int MOST = 200;

    /** A right storage may be slow. What was made there in one try is still there in the next, so each comes further. */
    private const int TRIES = 4;

    /** Seconds for one node when its program (from 1.2.1) tries as a job, with minutes for each step. */
    private const int PATIENCE = 900;

    /** @param array<string, mixed> $about kind save, test or found, the id of the place, and for a new one what it will be */
    public static function start(array $about, Place $place, User $user): string
    {
        if (! Cache::add("bakplus:trial-of:$user->id", true, 120)) {
            throw new Refusal('one_test', [], 429);
        }
        $nodes = Node::query()->when($place->nodes ?: null, fn ($query, array $ids) => $query->whereIn('id', $ids))->orderBy('id')->get()->filter(fn (Node $node): bool => Program::on($node)->whyNot('backup_exact') === null)->pluck('id')->values()->all();
        $seek = ($about['given'] ?? false) ? array_map(fn (int $node): array => ['seek', $node, 1, 0], $place->isLocal() ? $nodes : array_slice($nodes, 0, 1)) : [];
        $tasks = match ($about['kind']) {
            'found' => Part::query()->where('place_id', $place->id)->pluck('id')->map(fn (int $id): array => ['list', $id])->all(),
            default => [...$seek, ...($seek === [] ? [] : [['key']]), ...array_map(fn (int $node): array => ['try', $node], $nodes)],
        };
        $token = Str::random(40);
        self::keep($token, $about + ['user' => $user->id, 'tasks' => $tasks, 'of' => count($tasks), 'numbers' => [], 'seen' => [], 'results' => [], 'found' => [], 'troubles' => [], 'end' => null]);
        TryPlace::dispatch($token);

        return $token;
    }

    /** @return array<string, mixed> */
    public static function look(string $token, User $user): array
    {
        $trial = self::read($token);
        abort_if($trial === null || $trial['user'] !== $user->id, 404);
        if ($trial['end'] === null && $trial['at'] < time() - 110) {
            Cache::forget("bakplus:trial-of:$user->id");
            $trial['end'] = [503, ['message' => Refusal::words('interrupted'), 'code' => 'interrupted']];
        }
        if ($trial['end'] === null) {
            return ['done' => false, 'left' => count($trial['tasks']), 'of' => $trial['of'], 'slow' => ($trial['tries'] ?? 0) > 0 || (isset($trial['job']) && $trial['job']['since'] < time() - 15)];
        }
        Cache::forget("bakplus:trial:$token");

        return ['done' => true, 'status' => $trial['end'][0], 'body' => $trial['end'][1]];
    }

    public static function reader(string $token): ?User
    {
        return User::query()->find(self::read($token)['user'] ?? 0);
    }

    /** Whether the next question only looks how far a job on the node is. */
    public static function follows(string $token): bool
    {
        return isset(self::read($token)['job']);
    }

    /** One question. True when there is another one. */
    public static function step(string $token): bool
    {
        $trial = self::read($token);
        if ($trial === null || $trial['end'] !== null) {
            return false;
        }
        [$began, $before] = [microtime(true), $trial];
        try {
            $task = array_shift($trial['tasks']);
            try {
                $task === null ? self::finish($trial) : self::{$task[0]}($trial, ...array_slice($task, 1));
                $trial['tries'] = 0;
            } catch (Trouble $trouble) {
                if (! self::slow($trouble, microtime(true) - $began)) {
                    throw $trouble;
                }
                $tries = ($trial['tries'] ?? 0) + 1;
                if ($tries < self::TRIES) {
                    $trial = ['tries' => $tries] + $before;
                } else {
                    $trial['tries'] = 0;
                    self::giveUp($trial, $task);
                }
            }
        } catch (Refusal $refusal) {
            $trial['end'] = [422, ['message' => $refusal->getMessage(), 'code' => $refusal->reason]];
        } catch (Trouble $trouble) {
            $trial['end'] = [422, ['message' => self::words($trouble->reason), 'code' => $trouble->reason, 'more' => $trouble->more]];
        } catch (Throwable $trouble) {
            report($trouble);
            $trial['end'] = [500, ['message' => Refusal::words('unknown'), 'code' => 'unknown']];
        }
        if ($trial['end'] !== null && isset($trial['saved'])) {
            // It is saved. "Find old backups" does later what did not work now.
            $trial['end'] = $trial['saved'];
        }
        self::keep($token, $trial);
        if ($trial['end'] !== null) {
            Cache::forget("bakplus:trial-of:{$trial['user']}");
        }

        return $trial['end'] === null;
    }

    /** No answer in time says nothing about address and keys. The program calls it a trouble of the storage when restic itself waited too long. */
    private static function slow(Trouble $trouble, float $seconds): bool
    {
        return in_array($trouble->reason, ['too_slow', 'busy'], true) || ($trouble->reason === 'silent' && $seconds > 40) || ($trouble->reason === 'store' && str_contains($trouble->detail, 'within 50 seconds'));
    }

    /** @param array<mixed> $task */
    private static function giveUp(array &$trial, array $task): void
    {
        if ($task[0] !== 'try') {
            throw new Trouble('too_slow');
        }
        $trial['results'][] = ['node' => Node::query()->whereKey($task[1])->value('name') ?? '', 'ok' => false, 'code' => 'too_slow', 'message' => self::words('too_slow'), 'more' => [], 'made' => false];
    }

    /** The queue ended this one. */
    public static function cut(string $token): void
    {
        $trial = self::read($token);
        if ($trial !== null && $trial['end'] === null) {
            $trial['end'] = $trial['saved'] ?? [503, ['message' => Refusal::words('interrupted'), 'code' => 'interrupted']];
            self::keep($token, $trial);
            Cache::forget("bakplus:trial-of:{$trial['user']}");
        }
    }

    private static function keep(string $token, array $trial): void
    {
        Cache::put("bakplus:trial:$token", Crypt::encrypt(['at' => time()] + $trial), self::KEPT);
        if ($trial['end'] === null) {
            Cache::put("bakplus:trial-of:{$trial['user']}", true, 120);
        }
    }

    private static function read(string $token): ?array
    {
        $kept = Cache::get("bakplus:trial:$token");

        return $kept === null ? null : Crypt::decrypt($kept);
    }

    /** The owner is just testing, so nobody is sent to an administrator who should test. */
    private static function words(string $reason): string
    {
        return Refusal::words(in_array($reason, ['store', 'store_keys', 'too_slow', 'no_connection', 'address_unknown'], true) ? "{$reason}_test" : $reason);
    }

    private static function place(array $trial): Place
    {
        $place = $trial['id'] === null ? new Place : Place::query()->find($trial['id']) ?? throw new Refusal('place_gone');

        return isset($trial['place']) ? $place->fill($trial['place']) : $place;
    }

    /**
     * Is there something under this number? A wrong key is asked with, so that no node learns a right one from the search: "wrong" means that
     * there is something.
     */
    private static function seek(array &$trial, int $node, int $number, int $empty): void
    {
        $place = self::place($trial);
        $program = Program::on(Node::query()->findOrFail($node));
        $until = time() + 30;
        while ($empty < self::EMPTY && $number <= self::MOST && time() < $until) {
            $there = false;
            try {
                $program->backupServers(['password' => Str::random(40)] + $place->address($number));
            } catch (Trouble $trouble) {
                $there = $trouble->reason === 'wrong_key' ? true : throw $trouble;
            }
            if ($there) {
                $trial['seen'][] = ['number' => $number, 'node' => $place->isLocal() ? $node : null, 'asked' => $node];
            }
            $empty = $there ? 0 : $empty + 1;
            $number++;
        }
        if ($empty < self::EMPTY && $number <= self::MOST) {
            array_unshift($trial['tasks'], ['seek', $node, $number, $empty]);
        }
    }

    /** All keys are made from the one that was typed, so one of them says whether it is right. */
    private static function key(array &$trial): void
    {
        $first = $trial['seen'][0] ?? null;
        if ($first !== null) {
            Program::on(Node::query()->findOrFail($first['asked']))->backupServers(self::place($trial)->address($first['number']));
        }
    }

    private static function try(array &$trial, int $node): void
    {
        $node = Node::query()->findOrFail($node);
        $place = self::place($trial);
        if (isset($trial['job'])) {
            self::follow($trial, $node, $place);

            return;
        }
        $known = $place->exists ? Part::query()->where(['place_id' => $place->id, 'node_id' => $node->id])->value('number') : null;
        // On its own disk a node goes on where it was; elsewhere nobody knows which part was its.
        $known ??= array_find($trial['seen'], fn (array $one): bool => $one['node'] === $node->id)['number'] ?? null;
        $number = $known ?? 1 + max([0, ...array_column($trial['seen'], 'number'), ...$trial['numbers'], ...($place->exists ? [Part::next($place) - 1] : [])]);
        $trial['numbers'][$node->id] = $number;
        $began = microtime(true);
        $program = Program::on($node);
        try {
            if ($program->can('backup_try')) {
                $trial['job'] = ['id' => $program->tryPlace($place->address($number)), 'since' => time()];
                array_unshift($trial['tasks'], ['try', $node->id]);

                return;
            }
            self::result($trial, $node, $program->testPlace($place->address($number)));
        } catch (Trouble $trouble) {
            if (self::slow($trouble, microtime(true) - $began)) {
                self::note($trouble, $node, $place);
                throw $trouble;
            }
            self::failed($trial, $node, $place, $trouble);
        }
    }

    /** The try runs on the node, as long as a slow storage needs. */
    private static function follow(array &$trial, Node $node, Place $place): void
    {
        $job = $trial['job'];
        try {
            $state = Program::on($node)->job($job['id']);
            if ($state['ended'] === null && $job['since'] > time() - self::PATIENCE) {
                array_unshift($trial['tasks'], ['try', $node->id]);

                return;
            }
            unset($trial['job']);
            if ($state['ended'] === null) {
                rescue(fn () => Program::on($node)->stop($job['id']), null, false);
            }
            match (true) {
                $state['ended'] === null => throw new Trouble('too_slow'),
                $state['status'] === 'done' => self::result($trial, $node, (bool) ($state['result']['made'] ?? false)),
                $state['status'] === 'failed' => throw Trouble::from((array) $state['problem']),
                default => throw new Trouble('silent'),
            };
        } catch (Trouble $trouble) {
            // The program is busy or starting anew: the job is asked for again, a few times.
            if (isset($trial['job']) && in_array($trouble->reason, ['silent', 'busy'], true) && ($job['missed'] ?? 0) < 5) {
                $trial['job']['missed'] = ($job['missed'] ?? 0) + 1;
                array_unshift($trial['tasks'], ['try', $node->id]);

                return;
            }
            unset($trial['job']);
            self::failed($trial, $node, $place, $trouble->reason === 'not_found' ? new Trouble('interrupted') : $trouble);
        }
    }

    private static function result(array &$trial, Node $node, bool $made): void
    {
        $trial['results'][] = ['node' => $node->name, 'ok' => true, 'code' => null, 'message' => null, 'more' => [], 'made' => $made];
    }

    private static function failed(array &$trial, Node $node, Place $place, Trouble $trouble): void
    {
        self::note($trouble, $node, $place);
        // restic can end before the program heard why the way over SFTP was closed, a key nobody confirmed for example. The next try says it.
        if ($trouble->reason === 'store' && str_contains($trouble->detail, 'unable to start the sftp session') && ($trial['again'] ?? 0) < 3) {
            $trial['again'] = ($trial['again'] ?? 0) + 1;
            array_unshift($trial['tasks'], ['try', $node->id]);

            return;
        }
        // It hung up before it answered. That says nothing about address and keys either.
        if ($trouble->reason === 'store' && preg_match('/connection closed|connection reset|unexpected EOF|: EOF|timeout/i', $trouble->detail) === 1) {
            $trouble = new Trouble('too_slow');
        }
        $trial['results'][] = ['node' => $node->name, 'ok' => false, 'code' => $trouble->reason, 'message' => self::words($trouble->reason), 'more' => $trouble->more, 'made' => false];
    }

    /** The sentence on the page is for people. What the program said exactly is in the log. */
    private static function note(Trouble $trouble, Node $node, Place $place): void
    {
        Log::info("Backups: storage {$place->name} from node {$node->name}: {$trouble->reason} {$trouble->detail}");
    }

    private static function list(array &$trial, int $part): void
    {
        $part = Part::query()->find($part);
        $node = $part?->worker();
        if ($node === null) {
            return;
        }
        $began = microtime(true);
        try {
            foreach (Program::on($node)->backupServers($part->address()) as $one) {
                $here = Saved::query()->where(['host' => $one['server'], 'part_id' => $part->id]);
                $owner = (clone $here)->value('uuid') ?? $one['server'];
                $trial['found'][] = [
                    'host' => $one['server'], 'part' => $part->id, 'node_name' => Node::query()->whereKey($part->node_id)->value('name') ?? $part->place()->folderOf($part->number), 'name' => Saved::fromTags($one['tags'] ?? [])['server'],
                    'count' => (int) $one['backups'], 'at' => CarbonImmutable::parse($one['time'])->toIso8601String(), 'known' => (clone $here)->count(), 'server' => Server::query()->where('uuid', $owner)->value('name'), 'owner' => $owner,
                ];
            }
        } catch (Trouble $trouble) {
            if (self::slow($trouble, microtime(true) - $began) && ($trial['tries'] ?? 0) < self::TRIES - 1) {
                throw $trouble;
            }
            $trial['troubles'][] = ['node' => $node->name, 'message' => self::words($trouble->reason)];
        }
    }

    /** The backups of servers that still exist come back into their lists by themselves. */
    private static function recall(array &$trial, int $part): void
    {
        $part = Part::query()->findOrFail($part);
        $program = Program::on($part->worker() ?? throw new Refusal('node_gone'));
        foreach (Server::query()->whereIn('uuid', array_column($program->backupServers($part->address()), 'server'))->get() as $server) {
            Saved::compare($server->uuid, $server->uuid, $part, $part->program($server->uuid)->backups($part->address()));
            TickCommand::known($server);
        }
    }

    private static function finish(array &$trial): void
    {
        if ($trial['kind'] === 'found') {
            $trial['end'] = [200, ['found' => $trial['found'], 'troubles' => $trial['troubles']]];
        } elseif ($trial['kind'] === 'test') {
            $trial['end'] = [200, ['nodes' => $trial['results']]];
        } elseif (isset($trial['saved'])) {
            $trial['end'] = $trial['saved'];
        } else {
            self::save($trial);
        }
    }

    /** Nothing is saved before it worked from one node at least. */
    private static function save(array &$trial): void
    {
        if (array_filter($trial['results'], fn (array $one): bool => $one['ok']) === []) {
            $first = $trial['results'][0] ?? ['code' => 'no_node', 'message' => Refusal::words('no_node'), 'more' => []];
            $trial['end'] = [422, ['message' => $first['message'], 'code' => $first['code'], 'more' => $first['more'], 'nodes' => $trial['results']]];

            return;
        }
        $place = self::place($trial);
        $new = ! $place->exists;
        DB::transaction(function () use ($place, $trial): void {
            $place->save();
            foreach ($trial['seen'] as $one) {
                Part::query()->createOrFirst(['place_id' => $place->id, 'number' => $one['number']], ['node_id' => $one['node']]);
            }
            foreach ($trial['numbers'] as $node => $number) {
                Part::query()->createOrFirst(['place_id' => $place->id, 'node_id' => $node], ['number' => $number]);
            }
        });
        $trial['saved'] = [$new ? 201 : 200, ['id' => $place->id, 'nodes' => $trial['results'], 'sheet' => $new && ! $trial['given'] ? $place->sheet() : null]];
        $trial['tasks'] = Part::query()->where('place_id', $place->id)->whereIn('number', array_column($trial['seen'], 'number'))->pluck('id')->map(fn (int $id): array => ['recall', $id])->all();
        // From here on it is saved, whatever comes of looking for old backups.
        if ($trial['tasks'] === []) {
            $trial['end'] = $trial['saved'];
        }
    }
}
