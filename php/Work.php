<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\User;

/**
 * A planned time of work: tell people, stop, do, start, check.
 *
 * status: planned, running, held (it needs a person), stopping (called off, servers are started again), done, cancelled
 *
 * @property int $id
 * @property int|null $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $title
 * @property string|null $about
 * @property string $zone
 * @property int $start_at
 * @property int $minutes
 * @property array<string, mixed> $tell see Shape
 * @property list<array<string, mixed>> $steps see Shape
 * @property string $pace
 * @property int $at_once
 * @property bool $quiet
 * @property string $status
 * @property string|null $note
 * @property bool $cancel
 * @property array<string, mixed> $told what was already said, so that it is never said twice
 * @property int $turn
 * @property int|null $wake_at
 * @property int|null $began_at
 * @property int|null $ended_at
 * @property int $made_at
 */
final class Work extends Model
{
    public const array OPEN = ['planned', 'running', 'held', 'stopping'];

    protected $table = 'plnr_works';

    public $timestamps = false;

    /** Whether the last change gave it another time. Then people are told again. */
    public bool $moved = false;

    protected $guarded = [];

    protected $attributes = ['cancel' => false, 'told' => '{}', 'turn' => 0, 'status' => 'planned'];

    protected function casts(): array
    {
        return ['tell' => 'array', 'steps' => 'encrypted:array', 'told' => 'array', 'quiet' => 'boolean', 'cancel' => 'boolean', 'start_at' => 'integer', 'minutes' => 'integer', 'wake_at' => 'integer', 'began_at' => 'integer', 'ended_at' => 'integer', 'made_at' => 'integer', 'server_id' => 'integer', 'user_id' => 'integer', 'turn' => 'integer', 'at_once' => 'integer'];
    }

    /** @return Collection<int, Part> */
    public function parts(): Collection
    {
        return Part::query()->where('work_id', $this->id)->orderBy('id')->get();
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    public function end(): int
    {
        return $this->start_at + $this->minutes * 60;
    }

    /** The moment at which something has to happen next while it waits for its time: a warning or the beginning. */
    public function ring(): void
    {
        $left = $this->tell['console'] ? array_diff($this->tell['minutes'], $this->told['minutes'] ?? []) : [];
        $this->wake_at = $left === [] ? $this->start_at : min($this->start_at, $this->start_at - max($left) * 60);
    }

    /** What two people who change it at the same time are told apart by. */
    public function mark(): string
    {
        return Guard::mark($this->title, $this->about, $this->start_at, $this->minutes, $this->zone, $this->tell, $this->steps, $this->pace, $this->at_once, $this->quiet, $this->status);
    }

    /**
     * What everybody may read who may look at Planner on a server: when, how long, and the title and the text that were written for them.
     *
     * @return array<string, mixed>
     */
    public function outline(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'about' => $this->about ?? '', 'zone' => $this->zone, 'start' => $this->start_at, 'minutes' => $this->minutes, 'status' => $this->status, 'note' => $this->note,
            'began' => $this->began_at, 'ended' => $this->ended_at, 'all' => $this->server_id === null];
    }

    /**
     * The same with how it is done, for those who plan.
     *
     * @param bool $commands whether the text of commands is in it; it can hold passwords
     * @return array<string, mixed>
     */
    public function whole(bool $commands): array
    {
        $steps = $commands ? $this->steps : array_map(fn (array $step): array => $step['type'] === 'command' ? ['type' => 'command', 'hidden' => true] : $step, $this->steps);
        $tell = $commands || $this->tell['with'] === null ? $this->tell : ['with' => null, 'hidden' => true] + $this->tell;

        return $this->outline() + ['by' => $this->user_name, 'mark' => $this->mark(), 'told' => ['minutes' => $this->told['minutes'] ?? [], 'news' => ($this->told['news'] ?? []) !== []],
            'tell' => $tell, 'steps' => $steps, 'pace' => $this->pace, 'at_once' => $this->at_once, 'quiet' => $this->quiet];
    }
}
