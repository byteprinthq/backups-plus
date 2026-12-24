<?php

declare(strict_types=1);

namespace Backups;

use Generator;
use GuzzleHttp\Psr7\Utils;
use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;

/** The files of a server through Wings: only for the few things of our own in its folder. The program on the node does the rest. */
final class Files
{
    /** Ours in the folder of a server, and never for long. Its path is refused to everybody who asks for files of a backup. */
    public const string HOME = '.backups-plus';

    /** What the extension Scanner puts into a server for a moment, to see whether the node still looks. It is nobody's file. */
    private const string PASSING = '/^\.scanner-check-\d+-[0-9a-f]+$/D';

    /** The same for the list of what a backup leaves out. */
    public const string LEFT_OUT = '/.scanner-check-[0-9]*-[0-9a-f]*';

    /** Bytes of the list of one folder, for well over a hundred thousand files. */
    private const int MOST = 24 * 1024 * 1024;

    /** Names kept together at once. */
    public const int AT_ONCE = 50_000;

    /** For the same list on a node with much to do. */
    private const int SECONDS = 40;

    private readonly FilesClient $files;

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /**
     * The names at the top of a server as a person may see them: through the closed folders of every extension, like the panel's own list,
     * but read the light way.
     *
     * @return list<string>
     */
    public static function top(Server $server): array
    {
        $light = new class implements ListsDirectories
        {
            public function list(Server $server, string $directory = '/'): array
            {
                $all = [];
                foreach (new Files($server)->entries(trim($directory, '/')) as $one) {
                    if (count($all) === Files::AT_ONCE) {
                        throw new Refusal('folder_full');
                    }
                    $all[] = ['name' => $one['name'], 'size' => $one['size'], 'directory' => $one['folder'], 'file' => ! $one['folder'], 'symlink' => $one['symlink']];
                }

                return $all;
            }
        };
        try {
            return array_column(app(ExtensionActionDecorators::class)->decorate(ListsDirectories::class, $light)->list($server), 'name');
        } catch (Refusal $refusal) {
            abort(409, $refusal->getMessage());
        }
    }

    /** What the server's own list leaves out of backups. */
    public function ignored(): string
    {
        try {
            $there = $this->stat('.pteroignore') !== null;
        } catch (Refusal) {
            // Too many files to look through: it is read straight away then, and without one Wings answers with an error.
            return rescue(fn (): string => $this->files->getContent('/.pteroignore', 32 * 1024), '', false);
        }

        return $there ? $this->files->getContent('/.pteroignore', 32 * 1024) : '';
    }

    /** @return list<string> what lies there now and is gone in a moment */
    public function passing(): array
    {
        $found = [];
        try {
            foreach ($this->entries('') as $one) {
                if (preg_match(self::PASSING, $one['name']) === 1) {
                    $found[] = $one['name'];
                }
            }
        } catch (Refusal) {
            // Not known then. The node refuses rather than to lose something.
        }

        return $found;
    }

    /** @return array{name: string, size: int, folder: bool, symlink: bool}|null */
    public function stat(string $path): ?array
    {
        $folder = dirname($path);
        $folder = $folder === '.' ? '' : $folder;
        // Asked for a folder that is not there, Wings answers with an error; its parent knows better.
        if ($folder !== '' && ! ($this->stat($folder)['folder'] ?? false)) {
            return null;
        }
        foreach ($this->entries($folder) as $one) {
            if ($one['name'] === basename($path)) {
                return $one;
            }
        }

        return null;
    }

    public function send(string $from, string $path, int $seconds): void
    {
        $file = Utils::streamFor(Utils::tryFopen($from, 'rb'));
        try {
            DaemonConnection::forNode($this->server->node)->request('POST', "/api/servers/{$this->server->uuid}/files/write", ['query' => ['file' => "/$path"], 'body' => $file, 'timeout' => $seconds]);
        } finally {
            $file->close();
        }
    }

    public function fetch(string $path, string $to, int $limit, int $seconds): void
    {
        if (($this->stat($path)['size'] ?? PHP_INT_MAX) > $limit) {
            throw new Refusal('database_changed');
        }
        DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => "/$path"], 'sink' => $to, 'timeout' => $seconds]);
    }

    /** Takes something of ours away, and our folder with it when that was the last. Not worth failing for. */
    public function tidy(string $path): bool
    {
        try {
            $home = strstr($path, self::HOME, true).self::HOME;
            try {
                if ($this->stat($home) === null) {
                    return true;
                }
            } catch (Refusal) {
                // Too many files around it to look. Deleting what is not there does no harm.
            }
            $this->files->deleteFiles('/', [$path]);
            if ($path !== $home && $this->isEmpty($home)) {
                $this->files->deleteFiles('/', [$home]);
            }

            return true;
        } catch (DaemonConnectionException) {
            return false;
        }
    }

    private function isEmpty(string $folder): bool
    {
        try {
            foreach ($this->entries($folder) as $one) {
                return false;
            }

            return true;
        } catch (Refusal) {
            return false;
        }
    }

    /**
     * What lies in a folder, one after the other. A person may have any number of files there, and the panel's own list checks and keeps them
     * all: with 20,000 it needs more memory than the queue has. Here only the bare answer is kept.
     *
     * @return Generator<int, array{name: string, size: int, folder: bool, symlink: bool}>
     */
    public function entries(string $folder): Generator
    {
        $began = microtime(true);
        try {
            // Above 2 MB the answer lies on the disk until it is read.
            $answer = DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => "/$folder"], 'timeout' => self::SECONDS])->toPsrResponse()->getBody();
        } catch (DaemonConnectionException $exception) {
            // Wings was there but did not come to the end of the list.
            throw microtime(true) - $began >= self::SECONDS ? new Refusal('folder_full') : $exception;
        }
        if ($answer->getSize() > self::MOST) {
            throw new Refusal('folder_full');
        }
        $text = (string) $answer;
        $answer->close();
        // Flat objects, side by side in a list. Each is read by itself.
        for ($at = 0; preg_match('/\G[\s\[,]*+(\{(?:[^"{}]++|"(?:[^"\\\\]++|\\\\.)*+")*+\})/s', $text, $found, 0, $at) === 1; $at += strlen($found[0])) {
            $one = json_decode($found[1], true, 4);
            if (is_string($one['name'] ?? null)) {
                yield ['name' => $one['name'], 'size' => (int) ($one['size'] ?? 0), 'folder' => (bool) ($one['directory'] ?? false), 'symlink' => (bool) ($one['symlink'] ?? false)];
            }
        }
        if (! in_array(trim(substr($text, $at)), [']', '[]', 'null'], true)) {
            throw new Refusal('node');
        }
    }
}
