<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Pterodactyl\Models\User;

/** Tells everybody about one work. It tries once: a message that comes twice is worse than one that is missing. */
final class Post implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    /** @param list<int|null>|null $only these people; null: everybody it is about */
    public function __construct(private readonly int $work, private readonly string $about, private readonly ?array $only)
    {
        $this->queue = 'low';
    }

    public function handle(): void
    {
        $work = Work::query()->find($this->work);
        if ($work === null) {
            return;
        }
        // Asked now, not when it was planned: a job can wait for a long time.
        foreach (User::query()->whereIn('id', $this->only === null ? Tell::candidates($work) : array_filter($this->only))->lazyById(200) as $user) {
            rescue(function () use ($work, $user): void {
                $letter = Letter::about($work, $this->about, $user, $this->only !== null);
                if (! $letter->shouldSend($user)) {
                    return;
                }
                if (! Zrzur::person($user, in_array($this->about, ['trouble', 'waits', 'missed', 'overlap', 'still', 'still_quiet'], true) ? 'trouble' : 'work', ['title' => $work->title, 'text' => $letter->said()], Tell::link($work, $user))) {
                    $user->notify($letter->locale($user->language ?? 'en'));
                }
            });
        }
    }
}
