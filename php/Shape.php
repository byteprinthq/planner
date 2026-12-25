<?php

declare(strict_types=1);

namespace Planner;

/** Everything that comes in goes through here and comes out with exactly the fields that are known. */
final class Shape
{
    /** The panel's own limit for the tasks of a schedule comes on top of it. */
    public const int STEPS = 20;

    /** What a person needs on the server for a step of planned work, by the names of the panel. */
    private const array RIGHTS = ['command' => ['control.console'], 'backup' => ['backup.create'], 'stop' => ['control.stop'], 'start' => ['control.start'], 'restart' => ['control.restart'], 'check' => [], 'wait' => [], 'hold' => []];

    /** @param array<array-key, mixed> $in @return array<string, mixed> see Moments */
    public static function at(array $in): array
    {
        $kind = self::one($in['kind'] ?? null, ['daily', 'weekly', 'monthly', 'minutes', 'hours', 'cron'], 'time');
        if ($kind === 'cron') {
            $cron = is_string($in['cron'] ?? null) && strlen($in['cron']) <= 200 ? trim((string) preg_replace('/\s+/', ' ', $in['cron'])) : '';
            self::must(Cron::valid($cron), 'cron');

            // A line written by hand is meant on the clock of the panel, as on its own page.
            return ['kind' => 'cron', 'cron' => $cron, 'zone' => Timed::panel()];
        }
        $at = ['kind' => $kind, 'zone' => self::zone($in['zone'] ?? null)];
        if ($kind === 'minutes') {
            return $at + ['every' => self::one($in['every'] ?? null, [5, 10, 15, 20, 30], 'time')];
        }
        if ($kind === 'hours') {
            return $at + ['every' => self::one($in['every'] ?? null, [1, 2, 3, 4, 6, 8, 12], 'time'), 'minute' => self::number($in['minute'] ?? 0, 0, 59, 'time')];
        }
        $times = is_array($in['times'] ?? null) && count($in['times']) <= 100 ? array_values(array_unique($in['times'], SORT_REGULAR)) : [];
        self::must($times !== [] && count($times) <= 12 && array_all($times, fn (mixed $time): bool => is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1), 'time');
        sort($times);
        $at['times'] = $times;
        if ($kind === 'weekly') {
            $days = is_array($in['days'] ?? null) && count($in['days']) <= 100 ? array_values(array_unique($in['days'], SORT_REGULAR)) : [];
            self::must($days !== [] && array_all($days, fn (mixed $day): bool => is_int($day) && $day >= 0 && $day <= 6), 'days');
            sort($days);
            $at['days'] = $days;
        } elseif ($kind === 'monthly') {
            // The panel's cron leaves the 29th to the 31st out in short months; "the last day" is there for that.
            $at['day'] = self::number($in['day'] ?? null, 0, 28, 'time');
        }

        return $at;
    }

    /**
     * The tasks of a schedule of the panel.
     *
     * @return list<array{action: string, payload: string, time_offset: int, continue_on_failure: bool}>
     */
    public static function tasks(mixed $in): array
    {
        self::must(is_array($in) && array_is_list($in) && $in !== [] && count($in) <= self::STEPS, 'steps');
        $tasks = [];
        foreach ($in as $place => $one) {
            $one = is_array($one) ? $one : [];
            try {
                $action = self::one($one['action'] ?? null, ['command', 'power', 'backup'], 'step');
                $tasks[] = [
                    'action' => $action,
                    'payload' => match ($action) {
                        'power' => self::one($one['payload'] ?? null, ['start', 'stop', 'restart', 'kill'], 'step'),
                        'command' => self::text($one['payload'] ?? null, 1, 1000, 'text'),
                        default => self::text($one['payload'] ?? '', 0, 4000, 'text', true),
                    },
                    'time_offset' => self::number($one['time_offset'] ?? 0, 0, 900, 'offset'),
                    'continue_on_failure' => ($one['continue_on_failure'] ?? false) === true,
                ];
            } catch (Refused $problem) {
                throw new Refused($problem->getMessage(), 422, $problem->about + ['step' => $place]);
            }
        }

        return $tasks;
    }

    /**
     * The steps of planned work. command text | backup | stop | start | restart | check minutes | wait minutes | hold text
     *
     * @return list<array<string, mixed>>
     */
    public static function steps(mixed $in, string $pace, int $servers): array
    {
        self::must(is_array($in) && array_is_list($in) && $in !== [] && count($in) <= self::STEPS, 'steps');
        $steps = [];
        foreach ($in as $place => $one) {
            $one = is_array($one) ? $one : [];
            try {
                $type = self::one($one['type'] ?? null, array_keys(self::RIGHTS), 'step');
                // "Wait for me" is for the machine as a whole. One server after the other would ask for every single one.
                self::must($type !== 'hold' || $pace === 'together' || $servers === 1, 'hold_each');
                $steps[] = ['type' => $type] + match ($type) {
                    'command' => ['text' => self::text($one['text'] ?? null, 1, 500, 'text')],
                    'wait' => ['minutes' => self::number($one['minutes'] ?? null, 1, 1440, 'minutes')],
                    'hold' => ['text' => self::text($one['text'] ?? '', 0, 200, 'text')],
                    default => [],
                };
            } catch (Refused $problem) {
                throw new Refused($problem->getMessage(), 422, $problem->about + ['step' => $place]);
            }
        }

        return $steps;
    }

    /** Who is told, when and how. @return array{console: bool, minutes: list<int>, text: string, with: string|null, people: bool, news: bool} */
    public static function tell(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        self::must(! is_array($in['minutes'] ?? null) || count($in['minutes']) <= 100, 'warnings');
        $minutes = is_array($in['minutes'] ?? null) ? array_values(array_unique($in['minutes'], SORT_REGULAR)) : [];
        self::must(count($minutes) <= 10 && array_all($minutes, fn (mixed $one): bool => is_int($one) && $one >= 1 && $one <= 1440), 'warnings');
        rsort($minutes);
        $console = ($in['console'] ?? false) === true;
        self::must(! $console || $minutes !== [], 'warnings');
        $with = $in['with'] ?? null;
        if ($with !== null) {
            $with = self::text($with, 1, 100, 'with');
            self::must(substr_count($with, '{text}') === 1, 'with');
        }

        return ['console' => $console, 'minutes' => $minutes, 'text' => self::text($in['text'] ?? '', $console ? 1 : 0, 200, 'warning'), 'with' => $with, 'people' => ($in['people'] ?? false) === true, 'news' => ($in['news'] ?? false) === true];
    }

    /** @param list<array<string, mixed>> $steps @param array<string, mixed> $tell @return list<string> */
    public static function rights(array $steps, array $tell, bool $quiet = false): array
    {
        $rights = $tell['console'] ? ['control.console'] : [];
        // To leave a schedule out is to change it.
        $quiet && $rights[] = 'schedule.update';
        foreach ($steps as $step) {
            array_push($rights, ...self::RIGHTS[$step['type']]);
        }
        // What is called off starts again what was stopped.
        if (in_array('control.stop', $rights, true)) {
            $rights[] = 'control.start';
        }

        return array_values(array_unique($rights));
    }

    /** Text from people, without what does not show and could turn a line around or begin a second one. */
    public static function text(mixed $in, int $least, int $most, string $word, bool $lines = false): string
    {
        self::short($in, $most, $word);
        $text = is_string($in) ? trim($lines ? str_replace("\r\n", "\n", $in) : $in) : '';
        self::must(($in === null || is_string($in)) && mb_check_encoding($text, 'UTF-8') && mb_strlen($text) >= $least && mb_strlen($text) <= $most
            && preg_match($lines ? '/[\x00-\x09\x0b-\x1f\x7f]/' : '/[\x00-\x1f\x7f\x{2028}\x{2029}]/u', $text) !== 1, $word, ['most' => $most]);

        return $text;
    }

    /** What is far too long is refused before anything reads through it. */
    private static function short(mixed $in, int $most, string $word): void
    {
        self::must(! is_string($in) || strlen($in) <= $most * 8, $word, ['most' => $most]);
    }

    public static function name(mixed $in, int $most = 80): string
    {
        self::short($in, $most, 'name');

        return self::text(is_string($in) ? self::clean($in) : null, 1, $most, 'name');
    }

    /** A name that comes from elsewhere is never refused, only cut. */
    public static function cut(string $in, int $most): string
    {
        return mb_substr(trim(self::clean(substr($in, 0, $most * 8))), 0, $most);
    }

    private static function clean(string $in): string
    {
        return (string) preg_replace('/\s*[\p{Cc}\x{2028}\x{2029}\x{202a}-\x{202e}\x{2066}-\x{2069}]+\s*/u', ' ', mb_scrub($in));
    }

    public static function zone(mixed $in): string
    {
        self::must(Days::known($in), 'zone');

        return $in;
    }

    public static function number(mixed $in, int $least, int $most, string $word): int
    {
        self::must(is_int($in) && $in >= $least && $in <= $most, $word, ['least' => $least, 'most' => $most]);

        return $in;
    }

    /**
     * @template T
     *
     * @param  list<T>  $all
     * @return T
     */
    public static function one(mixed $in, array $all, string $word): mixed
    {
        self::must(in_array($in, $all, true), $word);

        return $in;
    }

    /** @param array<string, string|int> $about */
    public static function must(bool $good, string $word, array $about = []): void
    {
        $good || throw new Refused($word, 422, $about);
    }
}
