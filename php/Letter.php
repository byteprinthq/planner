<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Pterodactyl\Models\User;

/** A mail about a planned work, in the language of whoever gets it. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    private const int NAMES = 20;

    /** @param array<string, string|int> $values @param bool $planner to whoever planned it, about how it goes */
    public function __construct(private readonly int $work, private readonly string $about, private readonly array $values, private readonly bool $planner, private readonly ?string $text, private readonly string $link, private readonly string $language)
    {
        $this->queue = 'low';
    }

    public static function about(Work $work, string $about, User $user, bool $planner = false): self
    {
        $language = $user->language ?? 'en';
        $time = fn (int $at): string => Carbon::createFromTimestamp($at, $work->zone)->locale(str_replace('-', '_', $language))->isoFormat('LLLL')." ($work->zone)";

        return new self($work->id, $about, ['title' => $work->title, 'start' => $time($work->start_at), 'end' => $time($work->end())], $planner, $about === 'planned' || $about === 'moved' ? $work->about : null, Tell::link($work, $user), $language);
    }

    /** The one sentence it comes down to. */
    public function said(): string
    {
        return $this->say($this->about);
    }

    /** @param array<string, string|int> $more */
    private function say(string $word, array $more = []): string
    {
        return (string) trans("ext-planner::said.$word", $more + $this->values, $this->language);
    }

    /** The queue asks this again right before the mail goes out: a right can have been taken away while it waited. */
    public function shouldSend(User $user, string $channel = 'mail'): bool
    {
        $work = Work::query()->find($this->work);
        $user = $user->fresh();

        return $work !== null && $user !== null && ($this->planner ? Tell::steers($work, $user) : Tell::servers($work, $user) !== []);
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(User $user): MailMessage
    {
        $work = $this->planner ? null : Work::query()->find($this->work);
        $servers = $work === null ? [] : Tell::servers($work, $user->fresh());
        $subject = $this->say("subject_$this->about");
        $mail = (new MailMessage)->subject($subject)->greeting($subject);
        $lines = [$this->said(), ...($this->text === null ? [] : explode("\n", $this->text))];
        if ($servers !== []) {
            $lines[] = $this->say('servers', ['list' => implode(', ', array_slice($servers, 0, self::NAMES))]);
            $more = count($servers) - self::NAMES;
            $more > 0 && $lines[] = $this->say('more', ['count' => $more]);
        }
        foreach ($lines as $line) {
            // Lines of a mail understand signs like # and [ ]; what somebody wrote must not become a link.
            $mail->line(preg_replace('/([\\\\`*_{}\[\]()#+\-!|<>])/', '\\\\$1', $line));
        }

        return $mail->action($this->say('open'), $this->link);
    }
}
