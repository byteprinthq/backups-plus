<?php

declare(strict_types=1);

namespace Backups;

use Closure;
use Illuminate\Support\Facades\Auth;
use Pterodactyl\Models\User;

/** The panel sets the language of a person for its pages, but not for its API and not for the queue. Our sentences are written there. */
final class Language
{
    public static function of(?User $reader, Closure $say): mixed
    {
        $before = app()->getLocale();
        app()->setLocale($reader->language ?? $before);
        try {
            return $say();
        } finally {
            app()->setLocale($before);
        }
    }

    /** Whoever is asking right now. In the queue nobody is, and the language stays the one that was set. */
    public static function ofReader(Closure $say): mixed
    {
        $reader = Auth::user();

        return self::of($reader instanceof User ? $reader : null, $say);
    }
}
