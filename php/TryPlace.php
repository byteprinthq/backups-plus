<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** One question to a storage, see Trial. */
final class TryPlace implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    /** Longer than the 58 seconds of a question to the node, shorter than the 90 after which the queue gives it to somebody else. */
    public int $timeout = 80;

    public function __construct(private readonly string $trial) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Options::fresh();
        if (Language::of(Trial::reader($this->trial), fn (): bool => Trial::step($this->trial))) {
            self::dispatch($this->trial)->delay(Trial::follows($this->trial) ? 1 : 0);
        }
    }

    public function failed(): void
    {
        Language::of(Trial::reader($this->trial), fn () => Trial::cut($this->trial));
    }
}
