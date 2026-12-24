<?php

declare(strict_types=1);

namespace Backups\Closed;

use Backups\Files as Own;
use Backups\Refusal;
use Illuminate\Routing\Events\RouteMatched;
use Pterodactyl\Contracts\Files;
use Pterodactyl\Http\Controllers\Api\Client\Servers\FileController;

/**
 * Our folder in a server holds written out databases and packed downloads for a while. Both have rights of their own, so nobody gets at
 * them by writing their path. A class of this folder stands in front of each thing the file manager can do.
 *
 * They are not one class with ten interfaces: Laravel gives a controller that asks for two of them the same object twice then.
 */
final class Door
{
    /** @var array<class-string, class-string> */
    public const array ACTIONS = [
        Files\ChangesFilePermissions::class => Permissions::class,
        Files\CompressesFiles::class => Compress::class,
        Files\CopiesFiles::class => Copy::class,
        Files\CreatesDirectories::class => Create::class,
        Files\DecompressesFiles::class => Decompress::class,
        Files\DeletesFiles::class => Delete::class,
        Files\ListsDirectories::class => Listing::class,
        Files\PullsFiles::class => Pull::class,
        Files\ReadsFileContents::class => Read::class,
        Files\RenamesFiles::class => Rename::class,
        Files\WritesFileContents::class => Write::class,
    ];

    public static function clean(string ...$parts): string
    {
        $path = [];
        foreach (explode('/', implode('/', $parts)) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return implode('/', $path);
    }

    public static function check(?string ...$parts): void
    {
        abort_if(explode('/', self::clean(...array_map(strval(...), $parts)))[0] === Own::HOME, 403, Refusal::words('closed'));
    }

    /** A download is a signed address, which the panel makes without asking any of the classes here. */
    public static function download(RouteMatched $event): void
    {
        $file = $event->request->input('file');
        if (is_string($file) && $event->route->getActionName() === FileController::class.'@download') {
            // The panel decodes the path once more before it signs it.
            self::check(rawurldecode($file));
        }
    }
}
