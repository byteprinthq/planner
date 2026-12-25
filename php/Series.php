<?php

declare(strict_types=1);

namespace Planner;

/**
 * One thing that runs by itself, once or again and again.
 *
 * What it does stands in marks: how many seconds after its beginning, what, and about how many seconds that takes.
 */
final class Series
{
    /** What an entry can do, from light to heavy. The heaviest gives the entry its colour. */
    public const array DOES = ['other' => 0, 'message' => 1, 'command' => 2, 'start' => 3, 'stop' => 4, 'restart' => 5, 'backup' => 6, 'update' => 7, 'wipe' => 8, 'work' => 9];

    /** What keeps the disk or the processor of a machine busy. */
    public const array HEAVY = ['start', 'restart', 'backup', 'update', 'wipe'];

    private ?bool $often = null;

    /**
     * @param string $from the id of the extension it belongs to, or "panel"
     * @param int $server 0: it is about more than one
     * @param string|null $name null: there is a word for it in every language
     * @param list<array{int, string, int}> $marks
     * @param array<string, mixed>|null $at see Moments; null: it comes at $moments only
     * @param list<int> $moments
     * @param int|null $next times before it are left out this time
     * @param string|null $page the page of the server on which it can be changed
     */
    public function __construct(
        public readonly string $key,
        public readonly string $from,
        public readonly int $server,
        public readonly ?string $name,
        public readonly array $marks,
        public readonly ?array $at,
        public readonly array $moments = [],
        public readonly ?int $next = null,
        public readonly ?string $page = null,
    ) {}

    public function does(): string
    {
        return array_reduce($this->marks, fn (string $most, array $mark): string => self::DOES[$mark[1]] > self::DOES[$most] ? $mark[1] : $most, 'other');
    }

    /** Seconds until the last of it is over. */
    public function length(): int
    {
        return array_reduce($this->marks, fn (int $most, array $mark): int => max($most, $mark[0] + $mark[2]), 0);
    }

    /** Comes so many times a day that a calendar would show nothing else. */
    public function often(): bool
    {
        return $this->often ??= match ($this->at['kind'] ?? null) {
            null => false,
            'minutes' => true,
            'cron' => count(Moments::between($this->at, $from = $this->next ?? time(), $from + 86400, Moments::OFTEN + 1)) > Moments::OFTEN,
            default => false,
        };
    }

    /** @return list<int> from $from on and before $to */
    public function between(int $from, int $to, int $most = 1000): array
    {
        return $this->at === null
            ? array_values(array_filter($this->moments, fn (int $one): bool => $one >= $from && $one < $to))
            : Moments::between($this->at, $from, $to, $most);
    }
}
