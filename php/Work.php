<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A short piece of a run. The panel's worker stops a job after a minute, so each hands over to the next. */
final class Work implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    public function __construct(public readonly int $run) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Options::fresh();
        $run = Run::query()->find($this->run);
        if ($run !== null && $run->status === 'running') {
            (new Worker($run))->go();
        }
    }
}
