<?php

declare(strict_types=1);

namespace Backups;

use Backups\Closed\Door;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Events\Extensions\ExtensionDisabling;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;
use RuntimeException;

final class BackupsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The words for the activity log of the server, next to the panel's own.
        $this->app->make('translation.loader')->addPath($this->extensionPath('resources', 'activity'));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Options::form()));
        $right = fn (string $key): string => (string) trans("ext-backups-plus::settings.right_$key");
        $this->registerPermissions($right('all'), array_combine(Guard::RIGHTS, array_map($right, Guard::RIGHTS)));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerCommands([TickCommand::class, KeyCommand::class, DatabaseCommand::class]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('backups-plus:tick')->everyMinute()->when(TickCommand::waits(...))->withoutOverlapping(5)->runInBackground());
        $this->wrapAction(SendsServerPower::class, fn (SendsServerPower $inner): SendsServerPower => new HoldsPower($inner));
        $this->wrapAction(ReinstallsServers::class, fn (ReinstallsServers $inner): ReinstallsServers => new HoldsReinstall($inner));
        // After every other extension, so that ours stands in front: one that moves deleted files into a trash would take our folder along.
        $this->app->booted(function (): void {
            foreach (Door::ACTIONS as $action => $closed) {
                $this->wrapAction($action, fn (object $inner): object => new $closed($inner));
            }
        });
        Event::listen(RouteMatched::class, Door::download(...));

        $this->listenToServerOperations(function (OperationCompleted $event): void {
            if (! $event->successful) {
                return;
            }
            if ($event->operation === 'delete') {
                Tables::ask(fn () => Care::query()->where('uuid', $event->serverUuid)->update(['gone_at' => CarbonImmutable::now(), 'next_at' => null]));
            } elseif ($event->operation === 'transfer' && ($server = Server::query()->where('uuid', $event->serverUuid)->first()) !== null) {
                Tables::ask(fn () => Care::query()->where('uuid', $event->serverUuid)->update(['node_id' => $server->node_id]));
            }
        });
        $handler = $this->app->make(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $handler->dontReportWhen(Tables::known(...));
        }
        // Nobody looks after a game that waits when this extension is off.
        Event::listen(ExtensionDisabling::class, function (ExtensionDisabling $event): void {
            if ($event->manifest->id === 'backups-plus') {
                Tables::ask(self::end(...));
            }
        });
        Event::listen(ExtensionRemoved::class, function (ExtensionRemoved $event): void {
            if ($event->identifier === 'backups-plus') {
                foreach (['runs', 'space', 'backups', 'cares', 'parts', 'places'] as $table) {
                    Schema::dropIfExists("bakplus_$table");
                }
                File::deleteDirectory(storage_path('app/backups-plus'));
                DB::table('migrations')->where('migration', 'like', '%_backups_plus_%')->delete();
            }
        });
    }

    /** Switched off or removed: nobody comes later, so everything ends and is tidied up now. What cannot be done is in the log of the panel. */
    private static function end(): void
    {
        $busy = Run::query()->whereIn('status', Run::BUSY)->get();
        $half = $busy->filter(fn (Run $run): bool => $run->kind === 'restore' && $run->data['how'] !== 'beside' && in_array($run->step, ['bringing', 'import', 'importing'], true));
        if ($half->isNotEmpty()) {
            // Ended here, a server would be left half of now and half of then.
            throw new InvalidExtensionException(Refusal::words('off_restoring', ['names' => $half->map(fn (Run $run): string => $run->server()?->name ?? '')->implode(', ')]));
        }
        $left = [];
        foreach ($busy as $run) {
            Worker::end($run->refresh());
        }
        foreach (Run::query()->where('hushed', true)->get() as $run) {
            if (! Game::goOn($run)) {
                $left[] = "{$run->uuid}: the game could not be told to write again; restart it";
            }
        }
        $ours = Run::query()->where(fn ($query) => $query->where(['kind' => 'download', 'status' => 'done'])->where('step', '!=', 'tidied'))->orWhere(fn ($query) => $query->where('kind', 'check')->whereNotNull('data->folder'))->orWhereIn('id', $busy->pluck('id'))->get();
        foreach ($ours->map(fn (Run $run): ?string => $run->data['tried'] ?? $run->uuid)->filter()->unique() as $uuid) {
            $server = Server::query()->where('uuid', $uuid)->first();
            if ($server !== null && ! (new Files($server))->tidy(Files::HOME)) {
                $left[] = "$uuid: the folder ".Files::HOME.' could not be deleted';
            }
        }
        Run::query()->where(['kind' => 'download', 'status' => 'done'])->update(['step' => 'tidied']);
        Dumps::tidyAll();
        if ($left !== []) {
            report(new RuntimeException('Backups was switched off, and this is left to do by hand. '.implode('. ', $left)));
        }
    }
}
