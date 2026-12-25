<?php

declare(strict_types=1);

namespace Planner;

use Closure;

/** What other extensions are given to put their own entries into the calendar. See docs/for-extensions.md. */
final class Entries
{
    private const int MOST = 20000;

    /** @var list<Series> */
    private array $all = [];

    /**
     * @param list<int>|null $servers null: every server
     * @param Closure(string, int): bool $may whether the person who looks has this right on this server
     */
    public function __construct(private readonly ?array $servers, private readonly int $from, private readonly int $to, private readonly Closure $may) {}

    /** The ids of the servers it is about; null means every server there is. @return list<int>|null */
    public function servers(): ?array
    {
        return $this->servers;
    }

    /** The calendar shows moments from here, in seconds since 1970 ... */
    public function from(): int
    {
        return $this->from;
    }

    /** ... and before here. */
    public function to(): int
    {
        return $this->to;
    }

    /**
     * One entry. For something that comes again, call it once for each time between from() and to().
     *
     * @param string $extension your id
     * @param string $key the same for every time of the same thing, for example "plan-12"
     * @param string $name in the language of the person: the panel has set it already
     * @param string $does one of Series::DOES
     * @param string|null $right who sees it: the name of a right on the server, for example "ext.yours.view"
     * @param string|null $page your page of the server, for example "yours"
     */
    public function add(string $extension, string $key, int $server, string $name, int $at, int $minutes = 0, string $does = 'other', ?string $right = null, ?string $page = null): void
    {
        if (count($this->all) >= self::MOST || $at < $this->from || $at >= $this->to || ($this->servers !== null && ! in_array($server, $this->servers, true)) || preg_match('/^[a-z0-9-]{1,40}$/D', $extension) !== 1) {
            return;
        }
        if ($right !== null && ! ($this->may)($right, $server)) {
            return;
        }
        $page = $page !== null && preg_match('#^[a-z0-9/_-]{1,100}$#D', $page) === 1 ? $page : null;
        $does = isset(Series::DOES[$does]) ? $does : 'other';
        $this->all[] = new Series("x:$extension:".substr(md5($key), 0, 12), $extension, $server, Shape::cut($name, 120) ?: $extension, [[0, $does, max(0, min(1440, $minutes)) * 60]], null, [$at], null, $page);
    }

    /** @return list<Series> */
    public function all(): array
    {
        return $this->all;
    }
}
