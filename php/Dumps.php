<?php

declare(strict_types=1);

namespace Backups;

use Generator;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The databases of a server as files in its backup. mariadb-dump writes them on the panel's machine; packed and encrypted they lie in a
 * folder of the server just before the backup and are taken away right after it. Nobody who can read files there can read them.
 *
 * A big database takes longer than the panel's queue lets a job run. So a process of its own does the work, and the steps of the run only
 * look how far it is.
 */
final class Dumps
{
    public const string FOLDER = Files::HOME.'/databases';

    /** Without a word from the database for so long it is given up. */
    private const array SILENT = ['write' => 120, 'read' => 600];

    private const int LONGEST = 1800;

    /** For sending one to the node and fetching it from there. */
    private const int SECONDS = 45;

    /** All databases are encrypted with it. It stays with the panel and is on the owner's sheet; no node ever gets it. */
    public static function key(): string
    {
        // Read anew each time: the queue's worker lives for hours, and one that had not seen the key yet would make a second one over it.
        $settings = new ExtensionSettings('backups-plus');

        return $settings->get('dump_key') ?? Cache::lock('bakplus:dump-key', 10)->block(8, function (): string {
            $settings = new ExtensionSettings('backups-plus');
            if (($key = $settings->get('dump_key')) === null) {
                $settings->setSecret('dump_key', $key = Place::newKey());
            }

            return $key;
        });
    }

    /** The one of now first, then those that came with storages of an earlier panel. @return list<string> */
    private static function all(): array
    {
        return [self::key(), ...Place::query()->get()->map(fn (Place $place): ?string => $place->config['dumps'] ?? null)->filter()->values()->all()];
    }

    public static function fileOf(string $database): string
    {
        return preg_replace('/[^A-Za-z0-9_.-]/', '_', $database).'.sql.gz.enc';
    }

    /** Where the files of a run lie on the panel's machine, for as long as it runs. */
    public static function folder(int $run): string
    {
        return storage_path("app/backups-plus/$run");
    }

    public static function tidy(int $run): void
    {
        File::deleteDirectory(self::folder($run));
    }

    /** Folders of runs that ended without coming to their end. */
    public static function tidyAll(): void
    {
        $busy = Run::query()->whereIn('status', Run::BUSY)->pluck('id')->all();
        foreach (File::isDirectory(storage_path('app/backups-plus')) ? File::directories(storage_path('app/backups-plus')) : [] as $folder) {
            if (! in_array((int) basename($folder), $busy, true)) {
                File::deleteDirectory($folder);
            }
        }
    }

    /** Starts the process. "write" makes the file of a database, "read" puts one back. */
    public static function start(Run $run, int $database, string $what): void
    {
        $folder = self::folder($run->id);
        File::ensureDirectoryExists($folder, 0700);
        File::delete(["$folder/$database.end"]);
        touch("$folder/$database.beat");
        $away = self::tool('setsid', 'nohup') ?? '';
        $line = implode(' ', array_map(escapeshellarg(...), [...($away === '' ? [] : [$away]), (string) (new PhpExecutableFinder)->find(false), base_path('artisan'), 'backups-plus:database', (string) $run->id, (string) $database, $what]));
        $process = Process::fromShellCommandline("$line >/dev/null 2>&1 </dev/null &", base_path());
        $process->setTimeout(10)->run();
    }

    /** What the process said at its end, null while it works. @return array<string, mixed>|null */
    public static function end(Run $run, int $database): ?array
    {
        $file = self::folder($run->id)."/$database.end";
        clearstatcache();
        if (is_file($file)) {
            return json_decode((string) file_get_contents($file), true) ?? ['code' => 'database_failed'];
        }
        $beat = @filemtime(self::folder($run->id)."/$database.beat");

        // Killed, or the machine was started anew.
        return $beat === false || $beat < time() - 30 ? ['code' => 'lost'] : null;
    }

    /** The process itself. */
    public static function work(Run $run, Database $database, string $what): void
    {
        $file = self::folder($run->id)."/$database->id";
        try {
            $end = $what === 'write' ? self::write($run, $database, $file) : self::read($run, $database, $file);
        } catch (Refusal $refusal) {
            $end = ['code' => $refusal->reason];
        } catch (Throwable $trouble) {
            report($trouble);
            $end = ['code' => 'database_failed'];
        }
        @unlink("$file.gz");
        file_put_contents("$file.new", json_encode($end));
        rename("$file.new", "$file.end");
    }

    /** @return array{code: string, sum: string, bytes: int, size: int} */
    private static function write(Run $run, Database $database, string $file): array
    {
        $tool = self::tool('mariadb-dump', 'mysqldump') ?? throw new Refusal('no_dump_tool');
        // Taken along for a restore it has to fit in any case: what is brought back is written over it.
        $limit = $run->kind === 'restore' ? PHP_INT_MAX : Options::number('database_mb') * 1024 * 1024;
        $host = $database->host;
        // As the panel's own user for this host: the user of the database may only be allowed to come from the node.
        $process = new Process([
            $tool, '--host='.$host->host, '--port='.$host->port, '--user='.$host->username, '--single-transaction', '--quick', '--routines', '--triggers', '--events',
            '--skip-lock-tables', '--no-tablespaces', '--skip-dump-date', '--default-character-set=utf8mb4', $database->database,
        ], null, ['MYSQL_PWD' => decrypt($host->password)], null, null);
        $packed = Utils::tryFopen("$file.gz", 'wb');
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        $sum = hash_init('sha256');
        $size = 0;
        $put = function (string $bytes) use ($packed): void {
            if (fwrite($packed, $bytes) !== strlen($bytes)) {
                throw new Refusal('panel_disk');
            }
        };
        self::follow($run, $process, "$file.beat", self::SILENT['write'], function (string $bytes) use (&$size, $limit, $sum, $gzip, $put): void {
            $size += strlen($bytes);
            if ($size > $limit) {
                throw new Refusal('database_big');
            }
            hash_update($sum, $bytes);
            $put(deflate_add($gzip, $bytes, ZLIB_NO_FLUSH));
        });
        $put(deflate_add($gzip, '', ZLIB_FINISH));
        fclose($packed);
        self::mustBeFine($process, $database, decrypt($host->password), 'database_failed');
        self::encrypt("$file.gz", "$file.enc", hash_final($sum), fn () => touch("$file.beat"));
        clearstatcache();

        return ['code' => 'done', 'sum' => (string) hash_file('sha256', "$file.enc"), 'bytes' => (int) filesize("$file.enc"), 'size' => $size];
    }

    /** It runs as the user of this one database, who cannot reach any other. @return array{code: string} */
    private static function read(Run $run, Database $database, string $file): array
    {
        $tool = self::tool('mariadb', 'mysql') ?? throw new Refusal('no_dump_tool');
        $host = $database->host;
        $process = new Process([
            $tool, '--host='.$host->host, '--port='.$host->port, '--user='.$database->username, '--binary-mode', '--local-infile=0', '--default-character-set=utf8mb4', '--connect-timeout=8', $database->database,
        ], null, ['MYSQL_PWD' => decrypt($database->password)], self::withoutDefiners(self::decrypt("$file.enc")), null);
        self::follow($run, $process, "$file.beat", self::SILENT['read'], fn () => null);
        self::mustBeFine($process, $database, decrypt($database->password), 'database_refused');

        return ['code' => 'done'];
    }

    /** @param callable(string): void $take */
    private static function follow(Run $run, Process $process, string $beat, int $silent, callable $take): void
    {
        $began = $heard = $looked = time();
        $process->start();
        try {
            foreach ($process->getIterator(Process::ITER_NON_BLOCKING) as $type => $bytes) {
                $now = time();
                if ($bytes === '') {
                    usleep(1000);
                } elseif ($type === Process::OUT) {
                    $heard = $now;
                    $take($bytes);
                }
                if ($now === $looked) {
                    continue;
                }
                $looked = $now;
                touch($beat);
                if ($now - $heard > $silent || $now - $began > self::LONGEST) {
                    throw new Refusal('database_slow');
                }
                $run->refresh();
                // Half a dump is of no use to anybody, half a database is worse than a whole one.
                if ($run->status !== 'running' || ($run->stopping && $silent === self::SILENT['write'])) {
                    throw new Refusal('stopped');
                }
            }
        } finally {
            $process->stop(0);
        }
    }

    private static function mustBeFine(Process $process, Database $database, string $secret, string $code): void
    {
        if (! $process->isSuccessful()) {
            // A database that cannot be read or filled is no failure of the extension. The page says which one it is, the log what the client said.
            Log::warning("Backups: database $database->id: ".mb_substr(str_replace($secret, '***', $process->getErrorOutput()), 0, 500));
            throw new Refusal($code);
        }
    }

    /**
     * The format of openssl, so that it can be opened without this panel:
     * openssl enc -d -aes-256-cbc -pbkdf2 -in shop.sql.gz.enc | gunzip > shop.sql
     *
     * The salt comes from the content: a database that did not change gives the same file again, and that is stored only once.
     */
    private static function encrypt(string $from, string $to, string $sum, callable $beat): void
    {
        $salt = substr(hash_hmac('sha256', $sum, self::key(), true), 0, 8);
        [$key, $iv] = self::keys(self::key(), $salt);
        $in = Utils::tryFopen($from, 'rb');
        $out = Utils::tryFopen($to, 'wb');
        chmod($to, 0600);
        $write = function (string $bytes) use ($out): void {
            if (fwrite($out, $bytes) !== strlen($bytes)) {
                throw new Refusal('panel_disk');
            }
        };
        $write("Salted__$salt");
        $bytes = (string) stream_get_contents($in, 1048576);
        do {
            $next = (string) stream_get_contents($in, 1048576);
            $done = (string) openssl_encrypt($bytes, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | ($next === '' ? 0 : OPENSSL_ZERO_PADDING), $iv);
            $write($done);
            $iv = substr($done, -16);
            $bytes = $next;
            $beat();
        } while ($bytes !== '');
        fclose($in);
        fclose($out);
    }

    /** Finds the key of a file and stands at its first byte afterwards. @param resource $in @return array{0: string, 1: string} */
    private static function opener($in): array
    {
        $head = (string) fread($in, 16);
        $first = (string) stream_get_contents($in, 16);
        fseek($in, 16);

        // Only the right key gives the first bytes of a gzip file.
        return array_find(array_map(fn (string $one): array => self::keys($one, substr($head, 8)), self::all()), fn (array $one): bool => str_starts_with((string) openssl_decrypt($first, 'aes-256-cbc', $one[0], OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $one[1]), "\x1f\x8b\x08")) ?? throw new Refusal('database_key');
    }

    /** @return Generator<int, string> the lines of the dump */
    private static function decrypt(string $from): Generator
    {
        $in = Utils::tryFopen($from, 'rb');
        [$key, $iv] = self::opener($in);
        $gzip = inflate_init(ZLIB_ENCODING_GZIP);
        $rest = '';
        $bytes = (string) stream_get_contents($in, 262144);
        while ($bytes !== '') {
            $next = (string) stream_get_contents($in, 262144);
            $plain = openssl_decrypt($bytes, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | ($next === '' ? 0 : OPENSSL_ZERO_PADDING), $iv);
            if ($plain === false) {
                throw new Refusal('database_changed');
            }
            $iv = substr($bytes, -16);
            $bytes = $next;
            $lines = explode("\n", $rest.inflate_add($gzip, $plain));
            $rest = (string) array_pop($lines);
            foreach ($lines as $line) {
                yield "$line\n";
            }
        }
        if ($rest !== '') {
            yield $rest;
        }
        fclose($in);
    }

    /** @return array{string, string} */
    private static function keys(string $key, string $salt): array
    {
        $both = openssl_pbkdf2($key, $salt, 48, 10000, 'sha256');

        return [substr($both, 0, 32), substr($both, 32)];
    }

    public static function send(Run $run, Server $server, int $id, string $file): void
    {
        (new Files($server))->send(self::folder($run->id)."/$id.enc", self::FOLDER.'/'.$file, self::SECONDS);
    }

    /**
     * Brings one from the folder of the server to the panel. Only what we wrote ourselves: whoever may write files could have put their
     * own commands into it.
     *
     * @param  array{name: string, file: string, sum: string, bytes: int}  $about
     */
    public static function fetch(Run $run, Server $server, int $id, string $path, array $about): void
    {
        File::ensureDirectoryExists(self::folder($run->id), 0700);
        $to = self::folder($run->id)."/$id.enc";
        (new Files($server))->fetch($path, $to, $about['bytes'], self::SECONDS);
        chmod($to, 0600);
        // What was found again at a storage only knows the first half of its sum.
        if (strlen($about['sum']) < 32 || ! hash_equals($about['sum'], substr((string) hash_file('sha256', $to), 0, strlen($about['sum'])))) {
            throw new Refusal('database_changed');
        }
        // Known now, before any file of the server is touched.
        $in = Utils::tryFopen($to, 'rb');
        self::opener($in);
        fclose($in);
    }

    /**
     * The dump line by line. "DEFINER=`root`@`%`" names a user of the host, which the database's own user may not do; without it the views,
     * triggers and routines belong to whoever brings them back. Rows of tables stay as they are.
     *
     * @param  iterable<string>  $lines
     * @return Generator<int, string>
     */
    private static function withoutDefiners(iterable $lines): Generator
    {
        foreach ($lines as $line) {
            yield str_starts_with($line, 'INSERT ') ? $line : (preg_replace('/^((?:\/\*!|CREATE ).*?)DEFINER=`[^`]*`@`[^`]*`/', '$1', $line) ?? $line);
        }
    }

    private static function tool(string ...$names): ?string
    {
        $finder = new ExecutableFinder;
        foreach ($names as $name) {
            if (($path = $finder->find($name)) !== null) {
                return $path;
            }
        }

        return null;
    }
}
