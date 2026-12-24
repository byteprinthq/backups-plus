<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Throwable;

/** Once a minute: starts what is due, and goes on with what stopped half way. */
final class TickCommand extends Command
{
    /** Seconds without a sign of life, after which a run counts as cut off. A step takes a minute at most. */
    private const int SILENT = 100;

    protected $signature = 'backups-plus:tick {--all : also do now what is done once an hour or once a day}';

    protected $description = 'Starts backups that are due and looks after the ones that run';

    public function handle(): int
    {
        $this->each('due', $this->due(...));
        $this->each('revive', $this->revive(...));
        if ($this->option('all') || Cache::add('bakplus:hour', true, 3500)) {
            $this->each('servers', $this->servers(...));
            $this->each('gone', $this->gone(...));
            $this->each('leftovers', $this->leftovers(...));
            $this->each('dumps', Dumps::tidyAll(...));
            $this->each('checks', $this->checks(...));
            $this->each('late', Told::late(...));
        }
        $this->each('settle', fn () => Care::query()->whereNull('gone_at')->where('rules_from', '<=', CarbonImmutable::now())->get()->each(Tidy::settle(...)));
        if ($this->option('all') || Cache::add('bakplus:day', true, 86000)) {
            $this->each('rules', $this->rules(...));
        }
        $this->each('look', $this->look(...));
        Run::go();

        return self::SUCCESS;
    }

    /**
     * Whether a tick would do anything. The panel's scheduler asks this every minute, so that an idle panel does not start itself anew for
     * nothing: one question to the database, and the hour and the day out of the cache.
     */
    public static function waits(): bool
    {
        try {
            if (! Cache::has('bakplus:hour') || ! Cache::has('bakplus:day')) {
                return true;
            }
            $now = CarbonImmutable::now();
            $all = [
                Care::query()->where('next_at', '<=', $now)->whereNull('gone_at'),
                Care::query()->whereNull('gone_at')->where(fn ($query) => $query->where('rules_from', '<=', $now)->orWhereNull('looked_at')->orWhere('looked_at', '<', $now->subDay())),
                Run::query()->where('status', 'waiting'),
                Run::query()->where('status', 'running')->where('beat_at', '<', $now->subSeconds(self::SILENT)),
                Run::query()->where('hushed', true)->whereNotIn('status', Run::BUSY)->where('ended_at', '>', $now->subDay()),
            ];
            $first = array_shift($all)->toBase()->selectRaw('1')->limit(1);
            foreach ($all as $query) {
                $first->unionAll($query->toBase()->selectRaw('1')->limit(1));
            }

            return $first->get()->isNotEmpty();
        } catch (Throwable) {
            // No tables yet, or no longer. What is wrong with them is said by the pages.
            return false;
        }
    }

    /** One part that fails does not keep the others from their work. */
    private function each(string $name, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $trouble) {
            $this->error("$name: {$trouble->getMessage()}");
            Tables::say($trouble);
        }
    }

    private function due(): void
    {
        $now = CarbonImmutable::now();
        foreach (Care::query()->whereNull('gone_at')->where('next_at', '<=', $now)->orderBy('next_at')->get() as $care) {
            $server = $care->server();
            if ($server === null) {
                $care->update(['gone_at' => $now]);

                continue;
            }
            // Suspended, being installed or closed by Plans: not a failure, the next time counts.
            if ($server->status === null && $server->transfer === null && Allowed::open($server)) {
                try {
                    Run::add('backup', $care->uuid, $server->node_id, ['kind' => 'plan'], null, Place::of($server)?->id);
                } catch (Refusal) {
                    // Something else is going on there. Next minute again.
                    continue;
                }
            }
            $care->update(['next_at' => Plan::next($care->plan, $now, $care->next_at)]);
        }
    }

    /** The panel's queue was restarted in between, or the node was not there when the game should go on. */
    private function revive(): void
    {
        foreach (Run::query()->where('status', 'running')->where('beat_at', '<', now()->subSeconds(self::SILENT))->pluck('id') as $id) {
            Work::dispatch($id);
        }
        Run::query()->where('hushed', true)->whereNotIn('status', Run::BUSY)->where('ended_at', '>', now()->subDay())->get()->each(Game::goOn(...));
    }

    /** New servers get the plan for all; renamed, moved and deleted ones are noted. */
    private function servers(): void
    {
        $servers = Server::query()->get(['id', 'uuid', 'name', 'node_id'])->keyBy('uuid');
        foreach (Care::query()->get() as $care) {
            $server = $servers->pull($care->uuid);
            if ($server === null) {
                if ($care->gone_at === null) {
                    $care->update(['gone_at' => CarbonImmutable::now(), 'next_at' => null]);
                }
            } elseif ($care->name !== $server->name || $care->node_id !== $server->node_id || $care->gone_at !== null) {
                $care->update(['name' => $server->name, 'node_id' => $server->node_id, 'gone_at' => null]);
            }
        }
        if (Options::get('plan') !== 'off') {
            $servers->each(Care::of(...));
        }
    }

    private function rules(): void
    {
        foreach (Care::query()->whereNull('gone_at')->get() as $care) {
            Tidy::rules($care);
        }
    }

    /** Backups of servers that were deleted wait for a while. Locked ones stay until somebody decides. */
    private function gone(): void
    {
        $days = Options::number('gone_days');
        foreach (Care::query()->whereNotNull('gone_at')->get() as $care) {
            $backups = Saved::query()->where('uuid', $care->uuid)->get();
            if ($backups->isEmpty() && ! Run::query()->where('uuid', $care->uuid)->whereIn('status', Run::BUSY)->exists()) {
                // Nothing is left to look after.
                DB::table('bakplus_space')->where('host', $care->uuid)->delete();
                Run::query()->where('uuid', $care->uuid)->delete();
                $care->delete();
            } elseif ($days > 0 && $care->gone_at < now()->subDays($days)) {
                Tidy::forget($backups->where('locked', false), $care->node_id);
            }
        }
        Run::query()->whereNotIn('status', Run::BUSY)->where('ended_at', '<', now()->subDays(30))->delete();
    }

    /** Files that were made for a download lie in the server for a day. */
    private function leftovers(): void
    {
        foreach (Run::query()->where(['kind' => 'download', 'status' => 'done'])->where('ended_at', '<', now()->subDay())->where('step', '!=', 'tidied')->get() as $run) {
            $server = $run->server();
            if ($server === null || (new Files($server))->tidy(Files::HOME.'/downloads/'.basename((string) $run->data['file']))) {
                $run->update(['step' => 'tidied']);
            }
        }
        // Files of a trial that could not be taken away right after it.
        foreach (Run::query()->where('kind', 'check')->whereNotIn('status', Run::BUSY)->whereNotNull('data->folder')->get() as $run) {
            $server = Server::query()->where('uuid', $run->data['tried'])->first();
            if ($server === null || (new Files($server))->tidy($run->data['folder'])) {
                $run->note(['folder' => null]);
            }
        }
    }

    private function checks(): void
    {
        $days = Options::number('check_days');
        foreach ($days === 0 ? [] : Place::query()->where('active', true)->get() as $place) {
            self::checkPlace($place, now()->subDays($days));
        }
    }

    /** Every node's part has to be checked for itself. How many were put in line, and those that are already. */
    public static function checkPlace(Place $place, ?\DateTimeInterface $since = null): int
    {
        $busy = Run::query()->where(['kind' => 'check', 'place_id' => $place->id])->whereIn('status', Run::BUSY)->get()->map(fn (Run $run): int => $run->data['part'])->all();
        $count = count($busy);
        foreach (Part::query()->where('place_id', $place->id)->get() as $part) {
            if (in_array($part->id, $busy, true) || ($since !== null && $part->checked_at !== null && $part->checked_at > $since)) {
                continue;
            }
            $first = $part->backups()->min('made_at');
            if ($first === null || ($since !== null && $part->checked_at === null && $first > $since) || ($node = $part->worker()) === null) {
                continue;
            }
            Run::add('check', null, $node->id, ['part' => $part->id], null, $place->id);
            $count++;
        }

        return $count;
    }

    /** Once a day for every server: is everything still where the list says? */
    private function look(): void
    {
        foreach (Care::query()->whereNull('gone_at')->where(fn ($query) => $query->whereNull('looked_at')->orWhere('looked_at', '<', now()->subDay()))->orderBy('looked_at')->limit(10)->get() as $care) {
            $care->update(['looked_at' => CarbonImmutable::now()]);
            $server = $care->server();
            if ($server !== null) {
                self::lookAt($server);
            }
        }
    }

    public static function lookAt(Server $server): int
    {
        // What is just being made or marked is not lost, and not new either.
        if (Run::query()->where('uuid', $server->uuid)->whereIn('status', Run::BUSY)->exists()) {
            return 0;
        }
        $new = 0;
        $spots = Saved::query()->where('uuid', $server->uuid)->distinct()->get(['host', 'part_id'])->map(fn (Saved $saved): array => [$saved->host, $saved->part_id])->all();
        $place = Place::of($server);
        $own = $place === null ? null : Part::query()->where(['place_id' => $place->id, 'node_id' => $server->node_id])->first();
        if ($own !== null) {
            $spots[] = [$server->uuid, $own->id];
        }
        foreach (array_unique($spots, SORT_REGULAR) as [$host, $id]) {
            $part = Part::query()->find($id);
            // Another node is not given the key every day only to look.
            if ($part === null || $part->node_id === null || ! Node::query()->whereKey($part->node_id)->exists()) {
                continue;
            }
            try {
                $new += Saved::compare($server->uuid, $host, $part, $part->program($host)->backups($part->address()));
            } catch (Trouble) {
                // Not to be reached now. That says nothing about the backups.
            }
        }
        self::known($server);

        return $new;
    }

    /** The last good one of a server nothing was known about. */
    public static function known(Server $server): void
    {
        Care::of($server);
        Care::query()->where('uuid', $server->uuid)->whereNull('good_at')->update(['good_at' => Saved::query()->where(['uuid' => $server->uuid, 'whole' => true])->max('made_at')]);
    }
}
