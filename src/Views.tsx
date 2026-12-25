import { cn } from '@pterodactyl/sdk';
import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import type { Tone } from './ui';
import { Dot } from './ui';
import { clock, dayOf, minuteOf, saysDay, shift, weekOf } from './time';
import { useWords } from './words';

/** One time of something in the calendar, whether it comes or has been. */
export interface Entry { id: string; at: number; length: number; title: string; kind: string; tone: Tone; out?: boolean; held?: boolean; clash?: boolean; past?: boolean; open: () => void }
export type Look = 'day' | 'week' | 'month' | 'list';

export const by = (entries: Entry[], zone: string, first: string) => {
    const days = new Map<string, Entry[]>();
    for (const one of entries) {
        // What began before the first day and still goes on stands on the first day.
        const day = dayOf(one.at, zone);
        const key = day < first ? first : day;
        days.set(key, [...(days.get(key) ?? []), one]);
    }
    return days;
};

const Line = ({ one, zone, wide }: { one: Entry; zone: string; wide?: boolean }) => {
    const { t } = useWords();
    return (
        <button type='button' className={cn('plnr-entry', wide && 'plnr-entry-wide')} data-out={one.out || undefined} data-past={one.past || undefined} onClick={one.open}>
            <Dot tone={one.tone} />
            <span className='plnr-numbers'>{clock(one.at, zone)}</span>
            <span dir='auto' className='plnr-entry-title'>{one.title}</span>
            {wide && <span className='plnr-quiet'>{one.kind}</span>}
            {one.out && <span className='plnr-hidden'>{t(one.held ? 'calendar.held' : 'calendar.out')}</span>}
            {one.clash && <span className={wide ? 'plnr-quiet' : 'plnr-hidden'}>{t('calendar.clash')}</span>}
        </button>
    );
};

export function List({ days, zone, today, first, count }: { days: Map<string, Entry[]>; zone: string; today: string; first: string; count: number }) {
    const { t, locale } = useWords();
    const all = Array.from({ length: count }, (_, n) => shift(first, n)).filter((day) => days.has(day));
    if (!all.length) return <p className='plnr-none'>{t('calendar.nothing')}</p>;
    return (
        <div className='plnr-days'>
            {all.map((day) => (
                <section key={day} aria-label={saysDay(day, locale)}>
                    <h3>{day === today ? t('calendar.today_is', { day: saysDay(day, locale) }) : saysDay(day, locale)}</h3>
                    {days.get(day)!.map((one) => <Line key={one.id} one={one} zone={zone} wide />)}
                </section>
            ))}
        </div>
    );
}

export function Month({ days, zone, today, month, onDay, cell, week }: { /** Only the week with this day. */ week?: string; days: Map<string, Entry[]>; zone: string; today: string; month: string; onDay: (day: string) => void; cell?: (day: string) => ReactNode }) {
    const { t, locale } = useWords();
    const first = weekOf(`${month.slice(0, 7)}-01`, locale);
    const weeks = week ? [weekOf(week, locale)] : Array.from({ length: 6 }, (_, n) => shift(first, n * 7)).filter((day) => day.slice(0, 7) <= month.slice(0, 7));
    return (
        <table className='plnr-month'>
            <thead>
                <tr>{Array.from({ length: 7 }, (_, n) => shift(first, n)).map((day) => <th key={day} scope='col' abbr={saysDay(day, locale, { weekday: 'long' })}>{saysDay(day, locale, { weekday: 'short' })}</th>)}</tr>
            </thead>
            <tbody>
                {weeks.map((week) => (
                    <tr key={week}>
                        {Array.from({ length: 7 }, (_, n) => shift(week, n)).map((day) => {
                            const all = days.get(day) ?? [];
                            return (
                                <td key={day} data-other={(!week && day.slice(0, 7) !== month.slice(0, 7)) || undefined} data-today={day === today || undefined}>
                                    <button type='button' className='plnr-date' aria-label={saysDay(day, locale)} aria-current={day === today ? 'date' : undefined} onClick={() => onDay(day)}>{Number(day.slice(8))}</button>
                                    {cell?.(day)}
                                    <div className='plnr-cell'>
                                        {all.slice(0, 3).map((one) => <Line key={one.id} one={one} zone={zone} />)}
                                        {all.length > 3 && <button type='button' className='plnr-more' onClick={() => onDay(day)}>{t('calendar.more', { count: all.length - 3 })}</button>}
                                    </div>
                                    {all.length > 0 && <span className='plnr-few' aria-hidden>{all.length}</span>}
                                </td>
                            );
                        })}
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

const HOUR = 44;
/** Narrower than this there is no room for seven letters of a name. */
const NAMED = 112;
const ROW = 24;
interface Block { one?: Entry; key: string; top: number; height: number; lane: number; of: number; more?: number; clash?: boolean }

/**
 * Entries that lie over each other stand side by side while each still has room for its name. Else they stand below each other over the
 * whole day: two of the same hour, and the others behind one press.
 */
function lanes(entries: Entry[], zone: string, width: number, opens: boolean): Block[] {
    const groups: Block[][] = [];
    let end = -1;
    for (const one of entries) {
        const top = (minuteOf(one.at, zone) / 60) * HOUR;
        // Room for one line of text, however short it takes.
        const height = Math.min(Math.max(ROW, (one.length / 3600) * HOUR), 24 * HOUR - top);
        if (top >= end) groups.push([]);
        const group = groups[groups.length - 1];
        const taken = new Set(group.filter((other) => other.top + other.height > top).map((other) => other.lane));
        let lane = 0;
        while (taken.has(lane)) lane++;
        group.push({ one, key: one.id, top, height, lane, of: 1 });
        end = Math.max(end, top + height);
    }
    let floor = 0;
    return groups.flatMap((group) => {
        const of = Math.max(...group.map((block) => block.lane)) + 1;
        if (of === 1 || width / of >= NAMED) {
            group.forEach((block) => (block.of = of));
            floor = Math.max(floor, ...group.map((block) => block.top + block.height));
            return group;
        }
        const hours = new Map<number, Block[]>();
        for (const block of group) {
            const hour = Math.floor(block.top / HOUR);
            hours.set(hour, [...(hours.get(hour) ?? []), block]);
        }
        return [...hours].flatMap(([hour, all]) => {
            // What is in the way of something is not the one to put away. Three take no more room than two and "1 more".
            const shown = opens && all.length > 3 ? [...all].sort((a, b) => Number(!!b.one!.clash) - Number(!!a.one!.clash)).slice(0, 2).sort((a, b) => a.top - b.top) : all;
            const rows = shown.length + (shown.length < all.length ? 1 : 0);
            const from = Math.min(Math.max(all[0].top, floor), 24 * HOUR - rows * ROW);
            floor = from + rows * ROW;
            const placed: Block[] = shown.map((block, n) => ({ ...block, top: from + n * ROW, height: ROW - 2, lane: 0 }));
            if (shown.length < all.length) placed.push({ key: `more-${hour}`, top: from + shown.length * ROW, height: ROW - 2, lane: 0, of: 1, more: all.length - shown.length, clash: all.some((block) => block.one!.clash && !shown.includes(block)) });
            return placed;
        });
    });
}

/** How wide one day is, as it is drawn now. */
function useWidth(count: number) {
    const ref = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(0);
    useLayoutEffect(() => {
        const column = ref.current;
        if (!column) return;
        const watch = new ResizeObserver(() => setWidth(column.clientWidth));
        setWidth(column.clientWidth);
        watch.observe(column);
        return () => watch.disconnect();
    }, [count]);
    return [ref, width] as const;
}

export function Hours({ days, zone, today, now, first, count, onDay }: { days: Map<string, Entry[]>; zone: string; today: string; now: number; first: string; count: number; onDay?: (day: string) => void }) {
    const { t, locale } = useWords();
    const all = Array.from({ length: count }, (_, n) => shift(first, n));
    const [column, width] = useWidth(count);
    return (
        <div className='plnr-hours' style={{ gridTemplateColumns: `3.25rem repeat(${count}, minmax(0, 1fr))` }}>
            {count > 1 && <span aria-hidden />}
            {count > 1 && all.map((day) => <button key={day} type='button' className='plnr-hours-day' data-today={day === today || undefined} aria-label={saysDay(day, locale)} onClick={() => onDay?.(day)}>{saysDay(day, locale, { weekday: 'short', day: 'numeric' })}</button>)}
            <div className='plnr-scale' aria-hidden style={{ height: 24 * HOUR }}>
                {Array.from({ length: 23 }, (_, hour) => <span key={hour} style={{ top: (hour + 1) * HOUR }}><bdi>{String(hour + 1).padStart(2, '0')}:00</bdi></span>)}
            </div>
            {all.map((day, place) => (
                <div key={day} ref={place === 0 ? column : undefined} role='group' className='plnr-column' aria-label={saysDay(day, locale)} style={{ height: 24 * HOUR }}>
                    {Array.from({ length: 23 }, (_, hour) => <i key={hour} aria-hidden className='plnr-hour' style={{ top: (hour + 1) * HOUR }} />)}
                    {lanes(days.get(day) ?? [], zone, width, !!onDay && count > 1).map(({ one, key, top, height, lane, of, more, clash }) => {
                        const tiny = width / of < NAMED;
                        const place = { top, height, insetInlineStart: `${(lane / of) * 100}%`, width: `calc(${100 / of}% - 2px)` };
                        if (!one) return <button key={key} type='button' className='plnr-block plnr-block-more' data-clash={clash || undefined} aria-label={`${saysDay(day, locale)}: ${t('calendar.more', { count: more! })}`} style={place} onClick={() => onDay?.(day)}>{tiny ? <span dir='ltr'>+{more}</span> : t('calendar.more', { count: more! })}</button>;
                        return (
                            <button key={key} type='button' className='plnr-block' data-tiny={tiny || undefined} title={`${clock(one.at, zone)} ${one.title}`} data-out={one.out || undefined} data-past={one.past || undefined} data-clash={one.clash || undefined} style={place} onClick={one.open}>
                                <Dot tone={one.tone} />
                                <span className='plnr-numbers'>{clock(one.at, zone)}</span> <span dir='auto' className={tiny ? 'plnr-hidden' : 'plnr-entry-title'}>{one.title}</span>
                                {one.out && <span className='plnr-hidden'>{t(one.held ? 'calendar.held' : 'calendar.out')}</span>}
                                {one.clash && <span className='plnr-hidden'>{t('calendar.clash')}</span>}
                            </button>
                        );
                    })}
                    {day === today && <span className='plnr-now' aria-hidden style={{ top: (minuteOf(now, zone) / 60) * HOUR }} />}
                </div>
            ))}
        </div>
    );
}

