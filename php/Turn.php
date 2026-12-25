<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A few seconds of one planned work, then the queue is free for others. Only the newest chain goes on: older jobs of the same work do nothing. */
final class Turn implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    public function __construct(public readonly int $work, public readonly int $turn) {}

    /** False: there is no queue in the background, and the scheduler does the work itself. */
    public static function send(int $work, int $turn, int $wait = 0): bool
    {
        if (config('queue.default') === 'sync') {
            return false;
        }
        self::dispatch($work, $turn)->delay($wait > 0 ? now()->addSeconds($wait) : null);

        return true;
    }

    public function handle(): void
    {
        gc_collect_cycles();
        if ((int) Work::query()->whereKey($this->work)->value('turn') !== $this->turn) {
            return;
        }
        $wait = Worker::turn($this->work);
        $wait === null || self::send($this->work, $this->turn, $wait);
    }
}
