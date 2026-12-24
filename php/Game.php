<?php

declare(strict_types=1);

namespace Backups;

use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** The running game of a server: is it on, make it save and stop writing, let it go on, switch it off and on. */
final class Game
{
    /**
     * Minecraft with worlds. Proxies have none: their eggs are left out by name. Newer versions say "Saved the game", older ones
     * "Saved the world".
     */
    private const array MINECRAFT = ['before' => ['save-off', 'save-all flush'], 'wait' => 'Saved the game|Saved the world', 'after' => ['save-on']];

    private const string PROXIES = '/velocity|bungee|waterfall|proxy|nukkit|bedrock|pocketmine/i';

    public function __construct(private readonly Server $server) {}

    /**
     * The owner's commands for the egg, or those we know.
     *
     * @return array{before: list<string>, wait: string, after: list<string>}|null
     */
    public static function commands(Server $server): ?array
    {
        foreach ((array) Options::get('games') as $game) {
            if (in_array($server->egg_id, $game['eggs'] ?? [], true)) {
                return $game['before'] === [] ? null : ['before' => $game['before'], 'wait' => $game['wait'] ?? '', 'after' => $game['after'] ?? []];
            }
        }
        $egg = $server->egg;

        return in_array('eula', $egg->inherit_features ?? [], true) && preg_match(self::PROXIES, $egg->name) !== 1 ? self::MINECRAFT : null;
    }

    public function isRunning(): bool
    {
        return $this->state() !== 'offline';
    }

    public function state(): string
    {
        $details = json_decode((string) json_encode(Daemon::server($this->server)->details()), true);

        return (string) ($details['state'] ?? 'offline');
    }

    public function power(string $signal): void
    {
        Daemon::server($this->server)->power($signal);
    }

    /** @param list<string> $commands */
    public function say(array $commands): void
    {
        if ($commands !== []) {
            Daemon::server($this->server)->commands($commands);
        }
    }

    /** The end of the console, to know later what is new. */
    public function lastLines(): string
    {
        return implode("\n", array_slice($this->lines(), -3));
    }

    /** Did the game answer since then with one of the words? */
    public function hasSaid(string $words, string $since): bool
    {
        $text = implode("\n", $this->lines());
        $at = $since === '' ? false : strrpos($text, $since);
        $new = $at === false ? $text : substr($text, $at + strlen($since));

        return array_any(explode('|', $words), fn (string $word): bool => trim($word) !== '' && str_contains($new, trim($word)));
    }

    /**
     * Lets a game that was told to stop writing go on. True when that is settled: it was told, or it is off and starts with writing on
     * anyway.
     */
    public static function goOn(Run $run): bool
    {
        $server = $run->server();
        if ($server === null || ! $run->hushed) {
            $run->update(['hushed' => false]);

            return true;
        }
        try {
            $game = new self($server);
            if (in_array($game->state(), ['running', 'starting'], true)) {
                $game->say($run->data['after'] ?? []);
            }
        } catch (DaemonConnectionException) {
            return false;
        }
        $run->update(['hushed' => false]);

        return true;
    }

    /** @return list<string> */
    private function lines(): array
    {
        return app(ReadsServerLogs::class)->read($this->server, 100);
    }
}
