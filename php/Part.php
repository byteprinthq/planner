<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Database\Eloquent\Model;

/**
 * One server in a planned work.
 *
 * status: ready (for the step "step"), busy (in the middle of it), held, done, out (left out)
 *
 * @property int $id
 * @property int $work_id
 * @property int $server_id
 * @property int $node_id
 * @property string $name
 * @property string $status
 * @property int $step
 * @property string|null $note
 * @property bool $back
 * @property array<string, mixed> $data was_on: whether we stopped it while it ran; off: whether it is off because of us; since, sending, sent: about the step that goes on
 * @property list<array<string, mixed>> $log
 */
final class Part extends Model
{
    protected $table = 'plnr_parts';

    public $timestamps = false;

    protected $guarded = [];

    protected $attributes = ['status' => 'ready', 'step' => 0, 'back' => false, 'data' => '{}', 'log' => '[]'];

    protected function casts(): array
    {
        return ['back' => 'boolean', 'data' => 'array', 'log' => 'array', 'step' => 'integer', 'server_id' => 'integer', 'node_id' => 'integer', 'work_id' => 'integer'];
    }

    public function live(): bool
    {
        return ! in_array($this->status, ['done', 'out'], true);
    }

    public function put(string $key, mixed $value): void
    {
        $data = $this->data;
        $data[$key] = $value;
        $this->data = array_filter($data, fn (mixed $one): bool => $one !== null);
    }

    public function note(string $does, bool $good, ?string $note = null): void
    {
        $since = $this->data['since'] ?? time();
        $this->log = array_slice([...$this->log, array_filter(['does' => $does, 'at' => $since, 'took' => time() - $since, 'good' => $good, 'note' => $note], fn (mixed $one): bool => $one !== null)], -60);
    }

    /** Through with this step. */
    public function next(string $does, ?string $note = null): void
    {
        $this->note($does, true, $note);
        $this->fill(['step' => $this->step + 1, 'status' => 'ready', 'note' => null]);
        $this->calm();
    }

    /** It goes no further without a person. */
    public function hold(string $does, string $note): void
    {
        $this->note($does, false, $note);
        $this->fill(['status' => 'held', 'note' => $note]);
    }

    public function calm(): void
    {
        $this->data = array_intersect_key($this->data, ['was_on' => 1, 'off' => 1]);
    }

    /** How it stands, without how it is done. @return array<string, mixed> */
    public function outline(): array
    {
        return ['id' => $this->id, 'status' => $this->status, 'note' => $this->note, 'back' => $this->back, 'off' => ($this->data['off'] ?? false) === true];
    }

    /** The log names kinds of steps and a word for what went wrong, never what was sent or what came back. @return array<string, mixed> */
    public function whole(): array
    {
        return $this->outline() + ['server' => $this->server_id, 'name' => $this->name, 'node' => $this->node_id, 'step' => $this->step, 'since' => $this->data['since'] ?? null, 'log' => $this->log];
    }
}
