import type { At, Does, Side, Step, Task } from './api';
import { apart, list, span, weekday } from './time';
import type { Say } from './words';

/** "Every day at 04:00", from the words of a plan. */
export function when(t: Say, at: At, locale: string): string {
    const times = 'times' in at ? list(at.times.filter(Boolean), locale) : '';
    switch (at.kind) {
        case 'daily':
            return t('at.daily', { times });
        case 'weekly':
            return t('at.weekly', { days: list([1, 2, 3, 4, 5, 6, 0].filter((day) => at.days.includes(day)).map((day) => weekday(day, locale)), locale), times });
        case 'monthly':
            return at.day === 0 ? t('at.last', { times }) : t('at.monthly', { day: at.day, times });
        case 'minutes':
            return t('at.again', { span: span(at.every * 60, locale) });
        case 'hours':
            return at.minute === 0 ? t('at.again', { span: span(at.every * 3600, locale) }) : t('at.again_at', { span: span(at.every * 3600, locale), minute: at.minute });
        case 'cron':
            return t('at.cron', { cron: apart(at.cron) });
    }
}

export const nameOf = (t: Say, one: { name: string | null; from: string }) => (one.name === null ? t(`from.${one.from}`) : apart(one.name));

/** Where an entry comes from. Extensions we do not know are called by their id. */
export const fromOf = (t: Say, from: string) => {
    const known = t(`from.${from}`);
    return known === `from.${from}` ? from : known;
};
export const does = (t: Say, what: Does | string) => t(`does.${what}`);

export const taskSays = (t: Say, task: Task) => (task.action === 'command' ? t('step.command_text', { text: apart(task.payload) }) : task.action === 'backup' ? t('step.backup') : t(`step.${task.payload}`));
export const stepSays = (t: Say, step: Step, locale: string) =>
    step.type === 'command' ? (step.hidden ? t('step.command') : t('step.command_text', { text: apart(step.text ?? '') }))
    : step.type === 'wait' ? t('step.wait_for', { span: span((step.minutes ?? 0) * 60, locale) })
    : step.type === 'hold' && step.text ? t('step.hold_text', { text: apart(step.text) })
    : t(`step.${step.type}`);

export const conflict = (t: Say, first: Side, second: Side, clock: (at: number) => string) =>
    first.key === second.key
        ? t('conflict.inside', { name: nameOf(t, first), first: does(t, first.does), second: does(t, second.does), number: second.mark + 1, time: clock(second.at), until: clock(first.until) })
        : t('conflict.two', { first: nameOf(t, first), first_does: does(t, first.does), first_time: clock(first.at), second: nameOf(t, second), second_does: does(t, second.does), second_time: clock(second.at) });
