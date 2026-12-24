<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/**
 * Carries out a run in small steps. Each step can be begun again after a stop of the panel: what was done is in the row of the run, and the
 * long work is done by the program on the node, which does not mind when nobody asks for a while.
 */
final class Worker
{
    /** Seconds after which no new step is begun. */
    private const int SPAN = 20;

    /** Goes away by itself, so a backup is tried again. */
    private const array PASSING = ['store', 'silent', 'interrupted', 'store_busy', 'no_connection', 'address_unknown', 'too_slow', 'busy', 'node', 'updating'];

    private const int STOP_SECONDS = 120;

    /** A step that was begun so often without coming to its end is given up, so that it does not stand in the way of the others. */
    private const int STARTS = 5;

    /** Nothing was changed yet and nothing runs on the node: here it can end at once. */
    private const array EASY = ['begin', 'stop', 'dump', 'dumping', 'sending', 'hush', 'save', 'fetch', 'collect', 'bring'];

    public function __construct(private readonly Run $run) {}

    public function go(): void
    {
        $lock = Cache::lock("bakplus:run:{$this->run->id}", 70);
        if (! $lock->get()) {
            return;
        }
        $wait = null;
        $began = microtime(true);
        try {
            $this->run->refresh();
            do {
                if ($this->run->starts >= self::STARTS) {
                    throw new Refusal('stuck');
                }
                $this->run->update(['beat_at' => CarbonImmutable::now(), 'starts' => $this->run->starts + 1]);
                $wait = $this->run->status === 'running' ? $this->step() : null;
                $this->run->update(['starts' => 0]);
            } while ($wait === 0 && microtime(true) - $began < self::SPAN);
        } catch (Throwable $trouble) {
            $wait = $this->stumble($trouble);
        } finally {
            $lock->release();
        }
        if ($wait !== null) {
            Work::dispatch($this->run->id)->delay($wait > 0 ? now()->addSeconds($wait) : null);

            return;
        }
        Run::go();
    }

    /** Seconds until the next step, 0 for at once, null when it is over. */
    private function step(): ?int
    {
        if ($this->run->stopping && $this->run->job === null && in_array($this->run->step, self::EASY, true)) {
            throw new Refusal('stopped');
        }

        $this->stillAllowed();

        return match ($this->run->kind) {
            'backup' => $this->backup(),
            'restore' => $this->restore(),
            'download' => $this->download(),
            'forget' => $this->forget(),
            'mark' => $this->mark(),
            default => $this->check(),
        };
    }

    /** A run may have waited for hours. The person still has to be there and to have the right, before every part that needs one. */
    private function stillAllowed(): void
    {
        $data = $this->run->data;
        $needs = $this->run->user_id === null ? [] : match ([$this->run->kind, $this->run->step]) {
            ['backup', 'begin'] => ['make'],
            ['restore', 'begin'], ['restore', 'fetch'], ['restore', 'bring'] => ['restore', ...($data['how'] === 'exact' ? ['exact'] : []), ...($data['databases_back'] !== [] ? ['databases'] : [])],
            ['restore', 'import'] => $data['databases_back'] !== [] ? ['databases'] : [],
            ['download', 'begin'] => ['download'],
            ['forget', 'begin'] => ['delete'],
            default => [],
        };
        $server = $this->run->server();
        // Backups of a deleted server are only for administrators, who have no rights at a server.
        if ($needs === [] || $server === null) {
            return;
        }
        $this->need($server, ...$needs);
        if ($this->run->kind === 'restore') {
            $from = Server::query()->where('uuid', Saved::query()->find($data['backup'])?->uuid)->first();
            if ($from !== null && ! $from->is($server)) {
                $this->need($from, 'download');
            }
        }
    }

    private function need(Server $server, string ...$rights): void
    {
        $user = $this->run->user();
        if ($user === null || ! array_all($rights, fn (string $right): bool => Guard::can($user, $server, $right))) {
            throw new Refusal('right_gone');
        }
    }

    // A backup.

    private function backup(): ?int
    {
        return match ($this->run->step) {
            'begin' => $this->beginBackup(),
            'dump' => $this->dump('hush'),
            'dumping' => $this->dumping(),
            'sending' => $this->sending(),
            'hush' => $this->hush(),
            'save' => $this->save(),
            'saving' => $this->saving(),
            'proving' => $this->proving('second'),
            'second' => $this->second(),
            'copying' => $this->copying(),
            default => $this->endBackup(),
        };
    }

    private function beginBackup(): int
    {
        $server = $this->readyServer();
        $place = $this->placeFor($server);
        if (($full = Care::of($server)->full()) !== null) {
            throw new Refusal($full);
        }
        $this->run->update(['place_id' => $place->id, 'step' => 'dump']);
        $this->run->note(['dumps' => null, 'databases' => [], 'missing' => []]);

        return 0;
    }

    /** The next database, if there is one more. A process of its own writes it. */
    private function dump(string $next): int
    {
        $server = $this->server();
        $left = $this->run->data['dumps'] ?? null;
        if ($left === null) {
            $all = $server->databases()->pluck('database', 'id');
            // What is going to be written over is taken along in any case.
            $chosen = $all->intersect($this->run->data['databases_back'] ?? [])->keys()->all();
            $left = Care::of($server)->databases && Options::number('database_mb') > 0 ? $all->keys()->all() : $chosen;
        }
        $id = array_shift($left);
        $database = $id === null ? null : $server->databases()->find($id);
        $this->run->note(['dumps' => $left, 'base' => $database === null ? null : ['id' => $id, 'name' => $database->database, 'file' => Dumps::fileOf($database->database), 'tries' => 0]]);
        if ($database !== null) {
            $this->run->update(['now' => $database->database, 'step' => 'dumping']);
            Dumps::start($this->run, $id, 'write');

            return 2;
        }
        if ($id === null) {
            $this->run->update(['step' => $next, 'now' => null]);
        }

        return 0;
    }

    private function dumping(): int
    {
        $base = $this->run->data['base'];
        $end = Dumps::end($this->run, $base['id']);
        if ($end === null) {
            return 2;
        }
        if ($end['code'] === 'lost' && $base['tries'] < 2) {
            $this->run->note(['base' => ['tries' => $base['tries'] + 1] + $base]);
            Dumps::start($this->run, $base['id'], 'write');

            return 2;
        }
        if ($end['code'] !== 'done') {
            // The files are worth saving without it. The backup says that one is missing, and why.
            $this->miss($base['name'], $end['code'] === 'lost' ? 'database_failed' : $end['code']);

            return 0;
        }
        $this->run->note(['base' => $base + array_intersect_key($end, ['sum' => 0, 'bytes' => 0, 'size' => 0])]);
        $this->run->update(['step' => 'sending']);

        return 0;
    }

    private function sending(): int
    {
        $base = $this->run->data['base'];
        try {
            Dumps::send($this->run, $this->server(), $base['id'], $base['file']);
        } catch (DaemonConnectionException $trouble) {
            report($trouble);
            $this->miss($base['name'], 'database_not_sent');

            return 0;
        }
        $this->run->note(['databases' => [...$this->run->data['databases'], array_diff_key($base, ['tries' => 0])]]);
        $this->run->update(['step' => 'dump']);

        // A job of its own for the next one: each may take most of a minute.
        return 1;
    }

    private function miss(string $database, string $code): void
    {
        $this->run->note(['missing' => [...$this->run->data['missing'] ?? [], $database => $code]]);
        $this->run->update(['step' => 'dump']);
    }

    /** The game saves and then stops writing, so that its files fit together. */
    private function hush(): int
    {
        $data = $this->run->data;
        $server = $this->server();
        $game = new Game($server);
        if (! isset($data['hush'])) {
            $commands = Game::commands($server);
            if ($commands === null || $game->state() !== 'running') {
                $this->run->update(['step' => 'save']);

                return 0;
            }
            $this->run->note(['hush' => time(), 'wait' => $commands['wait'], 'after' => $commands['after'], 'since' => $game->lastLines()]);
            // First noted, then said: whatever happens in between, the game is told to go on.
            $this->run->update(['hushed' => $commands['after'] !== []]);
            $game->say($commands['before']);

            return 1;
        }
        $over = time() - $data['hush'] > 30;
        if ($data['wait'] === '' ? time() - $data['hush'] >= 5 : $game->hasSaid($data['wait'], $data['since'])) {
            $over = true;
        } elseif ($over) {
            $this->run->remark('not_confirmed');
        }
        if ($over) {
            $this->run->update(['step' => 'save']);
        }

        return $over ? 0 : 1;
    }

    private function save(): int
    {
        $server = $this->server();
        $part = Part::of($this->placeFor($server), $server->node_id);
        $part->mustHold($server);
        $data = $this->run->data;
        $kind = $this->run->kind === 'restore' ? 'safety' : $data['kind'];
        $job = Program::of($server)->backup($part->address(), $this->ignored($server), Saved::tags($server, $kind, $data['note'] ?? null, $this->run->user()?->username, $data['databases']));
        $this->run->note(['part' => $part->id]);
        $this->run->update(['job' => $job, 'step' => 'saving', 'percent' => null] + ($this->run->kind === 'restore' ? [] : ['place_id' => $part->place_id]));

        return 2;
    }

    private function saving(): int
    {
        $this->endHushInTime();
        $result = $this->result($this->server());
        if ($result === null) {
            return 2;
        }
        $this->run->note(['result' => $result]);
        $this->run->update(['step' => 'proving']);

        return 0;
    }

    /** What is said about a backup is what lies in it: the databases are looked for there, and what could not be read is named. */
    private function proving(string $next): int
    {
        $this->endHushInTime();
        $server = $this->server();
        $data = $this->run->data;
        $result = $data['result'];
        $part = Part::query()->findOrFail($data['part']);
        $missing = $data['missing'] ?? [];
        $held = $this->heldDumps($server, $part, $result['id'], $data['databases']);
        foreach ($data['databases'] as $one) {
            if (! in_array($one, $held, true)) {
                $missing[$one['name']] = 'database_not_saved';
            }
        }
        $own = fn (string $path): bool => str_starts_with($path, Files::HOME.'/');
        $unread = array_values(array_filter($result['unread'] ?? [], fn (string $path): bool => ! $own($path)));
        $count = max(0, (int) ($result['unread_count'] ?? 0) - count($result['unread'] ?? []) + count($unread));
        $whole = $count === 0 && $missing === [];
        $skipped = array_values(array_filter(array_column(array_filter($result['left_out'] ?? [], fn (array $one): bool => $one[1] === 'part'), 0), fn (string $path): bool => ! $own($path)));
        $saved = Saved::query()->updateOrCreate(['part_id' => $part->id, 'snapshot' => $result['id']], [
            'uuid' => $server->uuid, 'host' => $server->uuid, 'place_id' => $part->place_id, 'kind' => $this->run->kind === 'restore' ? 'safety' : $data['kind'], 'note' => $data['note'] ?? null, 'person' => $this->run->user()?->username,
            'files' => (int) $result['files'], 'size' => (int) $result['size'], 'added' => (int) $result['added'], 'databases' => $held ?: null,
            'whole' => $whole, 'lacks' => $whole ? null : ['files' => $unread, 'count' => $count, 'databases' => $missing], 'skipped' => $skipped ?: null,
            'remarks' => ($data['remarks'] ?? []) ?: null, 'made_at' => CarbonImmutable::now(), 'locked' => false, 'found' => false,
        ]);
        Space::note($server->uuid, $part->id, $result['space'] ?? null);
        $this->run->note(['saved' => $saved->id]);
        if ($this->run->kind === 'restore') {
            (new Files($server))->tidy(Files::HOME.'/databases');
            if (! $whole) {
                Run::add('mark', $server->uuid, $server->node_id, ['backup' => $saved->id], null, $saved->place_id);
            }
            if (array_diff($data['databases_back'], array_column($held, 'name')) !== []) {
                throw new Refusal('safety_databases');
            }
        }
        $this->run->update(['step' => $next]);

        return 0;
    }

    /** @param list<array<string, mixed>> $databases @return list<array<string, mixed>> those that really are in the backup */
    private function heldDumps(Server $server, Part $part, string $snapshot, array $databases): array
    {
        if ($databases === []) {
            return [];
        }
        try {
            $sizes = array_column(Program::of($server)->backupFiles($part->address(), $snapshot, Dumps::FOLDER)['items'], 'size', 'name');
        } catch (Trouble $trouble) {
            if ($trouble->reason !== 'not_found') {
                throw $trouble;
            }
            $sizes = [];
        }

        return array_values(array_filter($databases, fn (array $one): bool => ($sizes[$one['file']] ?? null) === $one['bytes']));
    }

    /** Once more at another place. Whatever goes wrong there does not spoil the first one. */
    private function second(): int
    {
        $place = Place::query()->find($this->run->place_id)?->second();
        $saved = Saved::query()->find($this->run->data['saved']);
        if ($place === null || $saved === null || $this->run->stopping) {
            $this->run->update(['step' => 'end']);

            return 0;
        }
        try {
            $server = $this->server();
            $part = Part::of($place, $server->node_id);
            $saved->update(['second_place_id' => $place->id, 'second_part_id' => $part->id]);
            $part->mustHold($server);
            $job = Program::of($server)->backup($part->address(), $this->ignored($server), Saved::tags($server, $saved->kind, $saved->note, $saved->person, $saved->databases ?? []));
            $this->run->update(['job' => $job, 'step' => 'copying', 'percent' => null]);
        } catch (Refusal|Trouble $trouble) {
            $saved->update(['second_code' => Refusal::codeOf($trouble)[0]]);
            $this->run->update(['step' => 'end']);
        }

        return 1;
    }

    private function copying(): int
    {
        $this->endHushInTime();
        $server = $this->server();
        $saved = Saved::query()->find($this->run->data['saved']);
        try {
            $result = $this->result($server);
            if ($result === null) {
                return 2;
            }
            if ($saved !== null) {
                $part = Part::query()->findOrFail($saved->second_part_id);
                Space::note($server->uuid, $part->id, $result['space'] ?? null);
                $same = (int) ($result['unread_count'] ?? 0) === 0 && count($this->heldDumps($server, $part, $result['id'], $saved->databases ?? [])) === count($saved->databases ?? []);
                $saved->update(['second_snapshot' => $result['id'], 'second_code' => $same ? null : 'copy_incomplete']);
            }
        } catch (Refusal|Trouble $trouble) {
            $this->run->update(['job' => null]);
            $saved?->update(['second_code' => Refusal::codeOf($trouble)[0]]);
        }
        $this->run->update(['step' => 'end']);

        return 0;
    }

    private function endBackup(): null
    {
        $server = $this->server();
        Game::goOn($this->run);
        (new Files($server))->tidy(Files::HOME.'/databases');
        $saved = Saved::query()->find($this->run->data['saved']);
        $care = Care::of($server);
        $care->update(['name' => $server->name, 'node_id' => $server->node_id]);
        if ($saved !== null && ! $saved->whole) {
            $care->update(['failures' => $care->failures + 1, 'failed_code' => 'incomplete', 'failed_at' => CarbonImmutable::now()]);
            Notice::aboutServer($care, $server, 'incomplete');
        } else {
            $care->update(['good_at' => CarbonImmutable::now(), 'failures' => 0, 'failed_code' => null, 'failed_at' => null, 'mailed_at' => null, 'late_told_at' => null]);
            Told::server('backup_done', $care, $server);
        }
        $this->countCopy($care, $server, $saved);
        $this->log($saved?->whole === false ? 'made_incomplete' : 'made', ['note' => $saved?->note ?? '', 'size' => $saved?->size ?? 0], $server);
        $this->finish();
        if ($saved !== null && ! $saved->whole) {
            Run::add('mark', $server->uuid, $server->node_id, ['backup' => $saved->id], null, $saved->place_id);
        }
        Tidy::rules($care);

        return null;
    }

    /** A second storage that fails for days is as bad as a first one, only nobody notices. */
    private function countCopy(Care $care, Server $server, ?Saved $saved): void
    {
        if ($saved?->second_place_id === null) {
            return;
        }
        if ($saved->second_code === null) {
            $care->update(['copy_failures' => 0, 'copy_mailed_at' => null]);

            return;
        }
        $care->update(['copy_failures' => $care->copy_failures + 1]);
        Notice::aboutCopy($care, $server, $saved->second_code);
    }

    // Bringing back.

    private function restore(): ?int
    {
        return match ($this->run->step) {
            'begin' => $this->beginRestore(),
            'stop' => $this->stop(),
            'dump' => $this->dump('save'),
            'dumping' => $this->dumping(),
            'sending' => $this->sending(),
            'save' => $this->save(),
            'saving' => $this->saving(),
            'proving' => $this->proving('fetch'),
            'fetch' => $this->fetch(),
            'fetching' => $this->fetching(),
            'collect' => $this->collect(),
            'bring' => $this->bring(),
            'bringing' => $this->bringing(),
            'import' => $this->import(),
            'importing' => $this->importing(),
            default => $this->endRestore(),
        };
    }

    private function beginRestore(): int
    {
        $server = $this->readyServer();
        $this->run->note(['databases' => [], 'dumps' => null, 'missing' => [], 'imports' => null]);
        // Beside the old files nothing is changed, so nobody has to leave the game and there is nothing to save first.
        if ($this->run->data['how'] === 'beside') {
            $this->run->update(['step' => 'bring']);

            return 0;
        }
        $game = new Game($server);
        if ($this->run->data['stop'] && $game->isRunning()) {
            if ($this->run->user_id !== null) {
                $this->need($server, 'stop');
            }
            $this->run->note(['was_on' => true, 'stopped' => time()]);
            $game->power('stop');
            $this->run->update(['step' => 'stop']);

            return 2;
        }
        $this->run->update(['step' => $this->run->data['safety'] ? 'dump' : 'fetch']);

        return 0;
    }

    private function stop(): int
    {
        if ((new Game($this->server()))->isRunning()) {
            if (time() - $this->run->data['stopped'] > self::STOP_SECONDS) {
                throw new Refusal('does_not_stop');
            }

            return 2;
        }
        $this->run->update(['step' => $this->run->data['safety'] ? 'dump' : 'fetch']);

        return 0;
    }

    private function comes(): string
    {
        return Files::HOME."/back-{$this->run->id}";
    }

    /** The databases first, into a folder of ours: before anything is changed they have to be here and to be what was saved. */
    private function fetch(): int
    {
        $server = $this->readyServer();
        $data = $this->run->data;
        if ($data['databases_back'] === []) {
            $this->run->update(['step' => 'bring']);

            return 0;
        }
        $saved = Saved::query()->find($data['backup']) ?? throw new Refusal('backup_gone');
        $wanted = [];
        foreach ($data['databases_back'] as $name) {
            $about = array_find($saved->databases ?? [], fn (array $one): bool => $one['name'] === $name) ?? throw new Refusal('database_not_saved');
            $database = $server->databases()->where('database', $name)->first() ?? throw new Refusal('database_gone');
            $wanted[] = ['id' => $database->id] + $about;
        }
        ['part' => $part, 'snapshot' => $snapshot] = $saved->source($server, $data['second'] ?? false);
        $options = array_filter(['to' => $this->comes(), 'from' => $saved->host === $server->uuid ? null : $saved->host]);
        $job = Program::of($server)->restore($part->address(), $snapshot, array_map(fn (array $one): string => Dumps::FOLDER.'/'.$one['file'], $wanted), false, $options);
        $this->run->note(['imports' => $wanted, 'collect' => $wanted]);
        $this->run->update(['job' => $job, 'step' => 'fetching', 'percent' => null]);

        return 2;
    }

    private function fetching(): int
    {
        if ($this->result($this->server()) === null) {
            return 2;
        }
        $this->run->update(['step' => 'collect']);

        return 0;
    }

    private function collect(): int
    {
        $left = $this->run->data['collect'];
        $one = array_shift($left);
        if ($one === null) {
            (new Files($this->server()))->tidy($this->comes());
            $this->run->update(['step' => 'bring', 'now' => null]);

            return 0;
        }
        $this->run->update(['now' => $one['name']]);
        Dumps::fetch($this->run, $this->server(), $one['id'], $this->comes().'/'.Dumps::FOLDER.'/'.$one['file'], $one);
        $this->run->note(['collect' => $left]);

        return 1;
    }

    private function bring(): int
    {
        $server = $this->readyServer();
        $data = $this->run->data;
        $saved = Saved::query()->find($data['backup']) ?? throw new Refusal('backup_gone');
        ['part' => $part, 'snapshot' => $snapshot] = $saved->source($server, $data['second'] ?? false);
        $options = array_filter(['to' => $data['to'] ?? null, 'overwrite' => $data['how'] === 'newer' ? 'newer' : null, 'from' => $saved->host === $server->uuid ? null : $saved->host]);
        if ($data['safety']) {
            // The node compares right before it writes: nothing is lost that this backup does not hold, except what a person let go.
            $safe = Saved::query()->findOrFail($data['saved']);
            $options['guard'] = ['place' => Part::query()->findOrFail($safe->part_id)->address(), 'id' => $safe->snapshot, 'let_go' => $data['let_go'] ?? null, 'own' => [Files::HOME, ...(new Files($server))->passing()]];
        }
        $job = Program::of($server)->restore($part->address(), $snapshot, $data['paths'], $data['how'] === 'exact', $options);
        $this->run->update(['job' => $job, 'step' => 'bringing', 'percent' => null]);

        return 2;
    }

    private function bringing(): int
    {
        $server = $this->server();
        if ($this->run->data['stop'] && ($this->run->data['looked'] ?? 0) < time() - 10) {
            // A schedule or another tool may start it in between; the game would write into files that are being replaced.
            $this->run->note(['looked' => time()]);
            $game = new Game($server);
            if ($game->isRunning()) {
                $this->run->remark('was_started');
                $this->run->note(['was_on' => true]);
                $game->power('kill');
            }
        }
        $result = $this->result($server);
        if ($result === null) {
            return 2;
        }
        $this->run->note(['result' => $result, 'touched' => $this->run->data['how'] !== 'beside']);
        $this->run->update(['step' => 'import']);

        return 0;
    }

    private function import(): int
    {
        $left = $this->run->data['imports'] ?? [];
        $one = array_shift($left);
        if ($one === null) {
            $this->run->update(['step' => 'end', 'now' => null]);

            return 0;
        }
        $this->run->note(['imports' => $left, 'base' => ['id' => $one['id'], 'name' => $one['name'], 'tries' => 0], 'touched' => true]);
        $this->run->update(['now' => $one['name'], 'step' => 'importing']);
        Dumps::start($this->run, $one['id'], 'read');

        return 2;
    }

    private function importing(): int
    {
        $base = $this->run->data['base'];
        $end = Dumps::end($this->run, $base['id']);
        if ($end === null) {
            return 2;
        }
        if ($end['code'] === 'lost' && $base['tries'] < 2) {
            // From its beginning: every table is made anew.
            $this->run->note(['base' => ['tries' => $base['tries'] + 1] + $base]);
            Dumps::start($this->run, $base['id'], 'read');

            return 2;
        }
        if ($end['code'] !== 'done') {
            $this->run->note(['not_back' => [...$this->run->data['not_back'] ?? [], $base['name']]]);
            $this->run->remark($end['code'] === 'lost' ? 'database_failed' : $end['code']);
        }
        $this->run->update(['step' => 'import']);

        return 0;
    }

    private function endRestore(): null
    {
        $server = $this->server();
        $data = $this->run->data;
        (new Files($server))->tidy(ltrim(($data['to'] ?? '').'/'.Files::HOME.'/databases', '/'));
        $this->startAgain($server, $data);
        $saved = Saved::query()->find($data['backup']);
        $this->log('restored', ['date' => $saved?->made_at->toDateTimeString() ?? '', 'what' => $data['paths'] === [] ? '/' : implode(', ', array_slice($data['paths'], 0, 10)), 'to' => $data['to'] ?? '', 'files' => $data['result']['files'] ?? 0], $server);
        if (($data['not_back'] ?? []) !== []) {
            // The files are all there, but this is not "done".
            $this->run->update(['step' => 'end_databases']);
            throw new Refusal('databases_left');
        }
        $this->finish();
        Told::restored($this->run, $server);

        return null;
    }

    /** Only when it ran before, and when the person still may. */
    private function startAgain(Server $server, array $data): void
    {
        if (! ($data['was_on'] ?? false) || ! $data['start']) {
            return;
        }
        $user = $this->run->user();
        if ($this->run->user_id !== null && ($user === null || ! Guard::can($user, $server, 'start'))) {
            $this->run->remark('not_started');

            return;
        }
        (new Game($server))->power('start');
    }

    // A file to take home.

    private function download(): ?int
    {
        $server = $this->server();
        $data = $this->run->data;
        if ($this->run->step === 'begin') {
            $server = $this->readyServer();
            $saved = Saved::query()->find($data['backup']) ?? throw new Refusal('backup_gone');
            ['part' => $part, 'snapshot' => $snapshot] = $saved->source($server, $data['second'] ?? false);
            $this->run->note(['file' => Files::HOME."/downloads/{$this->run->id}-{$data['name']}"]);
            $job = Program::of($server)->pack($part->address(), $snapshot, $data['path'], $this->run->data['file'], $saved->host === $server->uuid ? null : $saved->host);
            $this->run->update(['job' => $job, 'step' => 'packing']);

            return 2;
        }
        $result = $this->result($server);
        if ($result === null) {
            return 2;
        }
        $this->run->note(['result' => $result, 'file' => $result['file'] ?? $data['file']]);
        $this->log('packed', ['what' => $data['path'] === '' ? '/' : $data['path']], $server);
        $this->finish();

        return null;
    }

    // Deleting.

    private function forget(): ?int
    {
        if ($this->run->step === 'begin') {
            // As they are now: somebody may have locked one in between, and marking one changes its name at the storage.
            $all = Saved::query()->whereIn('id', $this->run->data['ids'])->where('locked', false)->get();
            if ($all->isEmpty()) {
                $this->finish();

                return null;
            }
            // The copies first: only when both are gone a backup leaves the list.
            $copies = $all->whereNotNull('second_snapshot');
            $second = $copies->isNotEmpty();
            [$part, $name] = $second ? ['second_part_id', 'second_snapshot'] : ['part_id', 'snapshot'];
            $all = $second ? $copies : $all;
            $first = $all->first();
            $group = $all->where($part, $first->$part)->where('host', $first->host);
            $now = ['ids' => $group->pluck('id')->all(), 'host' => $first->host, 'part' => $first->$part, 'second' => $second];
            $this->run->note(['group' => $now]);
            $part = Part::query()->find($first->$part);
            $node = $part?->worker();
            if ($node === null) {
                // Their storage was removed, or they lay on the disk of a node that is gone: there is nobody to ask, and nothing else to do.
                $this->forgotten($now);

                return 0;
            }
            try {
                // Some may be gone already, and then the program would refuse them all.
                $stand = self::stand($first->host, $node);
                $there = array_column(Program::of($stand)->backups($part->address()), 'id');
                $snapshots = array_values(array_intersect($group->pluck($name)->all(), $there));
                $job = $snapshots === [] ? null : Program::of($stand)->forget($part->address(), ['ids' => $snapshots]);
            } catch (Trouble $trouble) {
                if (! $second || in_array($trouble->reason, self::PASSING, true) && $this->run->tries < 2) {
                    throw $trouble;
                }
                $this->run->remark('copy_left');
                $job = null;
            }
            if ($job !== null) {
                $this->run->note(['group' => $now + ['node' => $node->id]]);
                $this->run->update(['job' => $job, 'step' => 'forgetting', 'place_id' => $part->place_id]);

                return 2;
            }
            $this->forgotten($now);

            return 0;
        }
        $group = $this->run->data['group'];
        $result = $this->result(self::stand($group['host'], Node::query()->find($group['node']) ?? throw new Refusal('node_gone')));
        if ($result === null) {
            return 2;
        }
        Space::note($group['host'], $group['part'], $result['space'] ?? null);
        $this->forgotten($group);
        $this->run->update(['step' => 'begin']);

        return 0;
    }

    /** @param array{ids: list<int>, second: bool} $group */
    private function forgotten(array $group): void
    {
        $these = Saved::query()->whereIn('id', $group['ids']);
        $group['second'] ? $these->update(['second_place_id' => null, 'second_part_id' => null, 'second_snapshot' => null, 'second_code' => null]) : $these->delete();
    }

    // What a person decided, and what is missing, is written onto the backup itself, so that it is known without this panel, too.

    private function mark(): ?int
    {
        $data = $this->run->data;
        $saved = Saved::query()->find($data['backup']);
        $side = $data['side'] ?? 'first';
        if ($saved === null || $side === 'done') {
            $this->finish();

            return null;
        }
        [$part, $name] = $side === 'first' ? ['part_id', 'snapshot'] : ['second_part_id', 'second_snapshot'];
        $next = ['side' => $side === 'first' ? 'second' : 'done'];
        if ($this->run->step === 'begin') {
            $part = $saved->$name === null ? null : Part::query()->find($saved->$part);
            $node = $part?->worker();
            if ($node === null) {
                $this->run->note($next);

                return 0;
            }
            $marks = $saved->marks();
            $job = Program::of(self::stand($saved->host, $node))->tag($part->address(), [$saved->$name], $marks['add'], $marks['remove']);
            $this->run->note(['node' => $node->id, 'old' => $saved->$name]);
            $this->run->update(['job' => $job, 'step' => 'marking']);

            return 1;
        }
        $result = $this->result(self::stand($saved->host, Node::query()->find($data['node']) ?? throw new Refusal('node_gone')));
        if ($result === null) {
            return 1;
        }
        $saved->update([$name => $result['ids'][$data['old']] ?? $saved->$name]);
        $this->run->note($next);
        $this->run->update(['step' => 'begin']);

        return 0;
    }

    // Are they whole?

    private function check(): ?int
    {
        $part = Part::query()->find($this->run->data['part']) ?? throw new Refusal('place_gone');
        $node = Node::query()->find($this->run->node_id) ?? throw new Refusal('node_gone');
        $stand = self::stand(self::nobody($part->id), $node);
        if ($this->run->step === 'begin') {
            $this->run->update(['job' => Program::of($stand)->check($part->address(), Options::number('check_part')), 'step' => 'checking']);

            return 3;
        }
        if ($this->run->step === 'checking') {
            if ($this->result($stand) === null) {
                return 3;
            }
            $part->update(['checked_at' => CarbonImmutable::now(), 'check_code' => null]);
            $this->run->update(['step' => 'try']);

            return 0;
        }

        return $this->tryOne($part, $node);
    }

    /**
     * A few small files of one backup are really brought back, into a folder of ours, read once more and compared with what was saved, and
     * taken away.
     */
    private function tryOne(Part $part, Node $node): ?int
    {
        $data = $this->run->data;
        if ($this->run->step === 'try') {
            $servers = Server::query()->where('node_id', $node->id)->whereNull('status')->pluck('uuid');
            $saved = $part->backups()->whereNull('missing_at')->whereIn('uuid', $servers)->whereColumn('uuid', 'host')->where('files', '>', 0)->inRandomOrder()->first();
            $files = $saved === null ? [] : $this->someFiles($saved, $part);
            if ($files === []) {
                $this->finish();

                return null;
            }
            $folder = Files::HOME."/trial-{$this->run->id}";
            $this->run->note(['tried' => $saved->uuid, 'files' => $files, 'folder' => $folder]);
            $server = Server::query()->where('uuid', $saved->uuid)->firstOrFail();
            $this->run->update(['job' => Program::of($server)->restore($part->address(), $saved->idAt($part), array_keys($files), false, ['to' => $folder, 'verify' => true]), 'step' => 'trying']);

            return 2;
        }
        $server = Server::query()->where('uuid', $data['tried'])->first() ?? throw new Refusal('server_gone');
        if ($this->result($server) === null) {
            return 2;
        }
        $files = new Files($server);
        foreach ($data['files'] as $path => $size) {
            if (($files->stat("{$data['folder']}/$path")['size'] ?? null) !== $size) {
                throw new Refusal('trial_differs');
            }
        }
        $this->tidyTrial($server);
        $part->update(['tried_at' => CarbonImmutable::now(), 'try_code' => null]);
        $this->finish();

        return null;
    }

    /** When it does not work now, the hourly work tries again. */
    private function tidyTrial(Server $server): void
    {
        if ((new Files($server))->tidy($this->run->data['folder'])) {
            $this->run->note(['folder' => null]);
        }
    }

    /** @return array<string, int> up to five small files with their sizes, from folders chosen by chance */
    private function someFiles(Saved $saved, Part $part): array
    {
        $program = Program::of(Server::query()->where('uuid', $saved->uuid)->firstOrFail());
        $found = [];
        $folders = [''];
        for ($looked = 0; $looked < 6 && $folders !== [] && count($found) < 5; $looked++) {
            $folder = array_shift($folders);
            $items = $program->backupFiles($part->address(), $saved->idAt($part), $folder)['items'];
            shuffle($items);
            foreach ($items as $item) {
                $path = ltrim("$folder/{$item['name']}", '/');
                if ($path === Files::HOME) {
                    continue;
                }
                if ($item['kind'] === 'folder') {
                    $folders[] = $path;
                } elseif ($item['kind'] === 'file' && $item['size'] > 0 && $item['size'] <= 5 * 1024 * 1024 && count($found) < 5) {
                    $found[$path] = (int) $item['size'];
                }
            }
            shuffle($folders);
        }

        return $found;
    }

    // What all of them need.

    /**
     * The end of the job on the node, or null while it runs.
     *
     * @return array<string, mixed>|null
     */
    private function result(Server $server): ?array
    {
        $program = Program::of($server);
        try {
            $state = $program->job((string) $this->run->job);
            if ($this->run->stopping && $state['ended'] === null && ! ($this->run->data['told'] ?? false)) {
                $program->stop((string) $this->run->job);
                $this->run->note(['told' => true]);
            }
        } catch (Trouble $trouble) {
            if ($trouble->reason === 'not_found') {
                throw new Refusal('interrupted');
            }
            $since = $this->run->data['silent'] ?? null;
            if ($since !== null && time() - $since > 1800) {
                throw $trouble;
            }
            $this->run->note(['silent' => $since ?? time()]);

            return null;
        }
        if (isset($this->run->data['silent'])) {
            $this->run->note(['silent' => null]);
        }
        $percent = ($state['total'] ?? 0) > 0 ? (int) min(99, floor($state['done'] * 100 / $state['total'])) : null;
        $this->run->update(['percent' => $state['ended'] === null ? $percent : $this->run->percent, 'now' => mb_substr((string) $state['now'], 0, 300)]);
        if ($state['ended'] === null) {
            return null;
        }
        $this->run->update(['job' => null, 'now' => null] + ($state['status'] === 'done' ? ['tries' => 0] : []));

        return match ($state['status']) {
            'done' => (array) $state['result'],
            'failed' => throw Trouble::from((array) $state['problem']),
            'stopped' => throw new Refusal('stopped'),
            default => throw new Refusal('interrupted'),
        };
    }

    private function stumble(Throwable $trouble): ?int
    {
        if ($trouble instanceof DaemonConnectionException) {
            $trouble = new Refusal('node');
        } elseif (! $trouble instanceof Refusal && ! $trouble instanceof Trouble) {
            report($trouble);
        }
        [$code, $detail] = Refusal::codeOf($trouble);
        $run = $this->run;
        if ($code === 'not_held' && $trouble instanceof Trouble) {
            $run->note(['not_held' => $trouble->more]);
        }
        // Two more tries for a backup and for deleting; and for everything while the node is only busy with something else.
        $patient = $code === 'busy' ? 40 : (in_array($run->kind, ['backup', 'forget', 'mark', 'check'], true) ? 2 : 0);
        if (in_array($code, self::PASSING, true) && $run->tries < $patient && ! $run->stopping) {
            // Said on the page: that it is tried again, and why. A node that is only busy is just waited for.
            $code === 'busy' || $run->note(['retry' => ['try' => $run->tries + 2, 'of' => $patient + 1, 'code' => $code]]);
            $run->update(['tries' => $run->tries + 1, 'starts' => 0, 'job' => $code === 'busy' ? $run->job : null]);
            // It is saved; only the question what is in it has no answer yet.
            if ($code !== 'busy' && $run->step === 'proving') {
                return 60;
            }
            if ($code !== 'busy' && $run->kind === 'backup') {
                Game::goOn($run);
                $run->note(['hush' => null, 'dumps' => null, 'databases' => [], 'missing' => []]);
                $run->update(['step' => isset($run->data['saved']) ? 'end' : 'begin']);
            } elseif ($code !== 'busy') {
                $run->update(['step' => 'begin']);
            }

            return $code === 'busy' ? 15 : 60;
        }
        $this->fail($code, $detail);

        return null;
    }

    private function fail(string $code, string $detail): void
    {
        $run = $this->run;
        $data = $run->data;
        $server = $run->server();
        $this->stopJob();
        // Counted before the run counts as ended, so that nobody sees the one without the other.
        $care = $run->kind === 'backup' && $server !== null && $code !== 'stopped' && ! isset($data['saved']) ? Care::of($server) : null;
        $care?->update(['failures' => $care->failures + 1, 'failed_code' => $code, 'failed_at' => CarbonImmutable::now()]);
        $run->update(['status' => $code === 'stopped' ? 'stopped' : 'failed', 'code' => $code, 'detail' => $detail ?: null, 'ended_at' => CarbonImmutable::now(), 'job' => null, 'now' => null]);
        // If the node cannot be reached now, the minute's work tries again.
        Game::goOn($run);
        if ($run->kind === 'check') {
            $part = Part::query()->find($data['part'] ?? 0);
            $trial = in_array($run->step, ['try', 'trying'], true);
            $part?->update($trial ? ['tried_at' => CarbonImmutable::now(), 'try_code' => $code] : ['checked_at' => CarbonImmutable::now(), 'check_code' => $code]);
            if ($trial && isset($data['tried'], $data['folder']) && ($tried = Server::query()->where('uuid', $data['tried'])->first()) !== null) {
                $this->tidyTrial($tried);
            }
            if ($part !== null && $code !== 'stopped') {
                Notice::aboutPlace($part->place(), $code);
            }

            return;
        }
        Dumps::tidy($run->id);
        if ($server === null || in_array($run->kind, ['forget', 'mark'], true)) {
            return;
        }
        if (in_array($run->kind, ['backup', 'restore'], true)) {
            (new Files($server))->tidy(ltrim(($data['to'] ?? '').'/'.Files::HOME.'/databases', '/'));
        }
        if ($run->kind === 'restore') {
            (new Files($server))->tidy($this->comes());
            // From the moment the node began to write files may be changed, unless it said that it did not begin.
            $touched = $data['how'] !== 'beside' && ! in_array($code, ['not_held', 'stopped_before'], true) && (($data['touched'] ?? false) || in_array($run->step, ['bringing', 'import', 'importing'], true));
            // Nothing was changed yet, so the server goes on as it was. Half replaced it stays off and a person decides.
            if (! $touched && ($data['was_on'] ?? false)) {
                rescue(fn () => $this->startAgain($server, ['start' => true] + $data));
            }
            if ($touched && $code !== 'databases_left') {
                $run->remark('half');
            }
        }
        if ($code === 'stopped') {
            return;
        }
        // The line in the activity log keeps the sentence, so it is written in the language of whoever wanted this, or of the owner.
        $this->log('failed', ['what' => $run->kind, 'reason' => Language::of(User::query()->find($run->user_id ?? $server->owner_id), fn (): string => Refusal::words($code))], $server);
        if ($care !== null) {
            Notice::aboutServer($care, $server, $code);
        }
        if ($run->kind === 'restore') {
            Told::restored($run, $server, $code);
        }
    }

    /** What nobody waits for any more does not go on by itself on the node. */
    private function stopJob(): void
    {
        $run = $this->run;
        if ($run->job === null) {
            return;
        }
        rescue(function () use ($run): void {
            $node = Node::query()->find($run->data['group']['node'] ?? $run->data['node'] ?? $run->node_id);
            $uuid = $run->kind === 'check' ? ($run->step === 'trying' ? $run->data['tried'] : self::nobody($run->data['part'])) : ($run->data['group']['host'] ?? $run->uuid);
            if ($node !== null) {
                Program::of(self::stand($uuid, $node))->stop((string) $run->job);
            }
        }, null, false);
    }

    /** The extension is switched off. What can be ended is ended and tidied up now, because nobody comes later. */
    public static function end(Run $run): void
    {
        (new self($run))->fail('stopped', 'switched off');
    }

    private function finish(): void
    {
        Dumps::tidy($this->run->id);
        $this->run->update(['status' => 'done', 'percent' => 100, 'now' => null, 'ended_at' => CarbonImmutable::now()]);
    }

    /** A first big backup can take hours, and a world that is never saved for hours is a danger of its own. */
    private function endHushInTime(): void
    {
        $since = $this->run->data['hush'] ?? null;
        if ($this->run->hushed && $since !== null && time() - $since > Options::number('hush_minutes') * 60 && Game::goOn($this->run)) {
            $this->run->remark('went_on');
        }
    }

    private function server(): Server
    {
        return $this->run->server() ?? throw new Refusal('server_gone');
    }

    private function readyServer(): Server
    {
        $server = $this->server();
        if ($server->isSuspended()) {
            throw new Refusal('suspended');
        }
        if ($server->status !== null || $server->transfer !== null) {
            throw new Refusal('server_busy');
        }
        if (($reason = Program::of($server)->whyNot('backup_exact')) !== null) {
            throw new Trouble($reason);
        }

        return $server;
    }

    private function placeFor(Server $server): Place
    {
        return Place::of($server) ?? throw new Refusal('no_place');
    }

    /** @return list<string> */
    private function ignored(Server $server): array
    {
        $own = Care::of($server)->ignored ?? rescue(fn (): string => (new Files($server))->ignored(), '', false);
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $own)), fn (string $line): bool => $line !== ''));

        // Of our own folder only the databases belong into a backup, and these whatever the lines above say.
        return [...$lines, Files::LEFT_OUT, '!/'.Files::HOME.'/', '/'.Files::HOME.'/*', '!/'.Files::HOME.'/databases/', '!/'.Files::HOME.'/databases/**'];
    }

    /** @param array<string, string|int> $about */
    private function log(string $event, array $about, Server $server): void
    {
        $log = Activity::event("backups-plus:$event")->subject($server)->property($about);
        $user = $this->run->user();
        ($user === null ? $log : $log->actor($user))->log();
    }

    /**
     * In place of a server that is no longer there, or not on this node: the program only needs its name and the way to the node. Never
     * saved. What the egg of the server that asks hides stays hidden.
     */
    public static function stand(string $uuid, Node $node, ?Server $for = null): Server
    {
        return (new Server)->forceFill(['uuid' => $uuid, 'node_id' => $node->id, 'disk' => 0])->setRelation('node', $node)->setRelation('egg', $for?->egg);
    }

    /** A name no server has, for work that is about a whole part. */
    public static function nobody(int $part): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $part);
    }
}
