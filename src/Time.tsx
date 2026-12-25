import { Input, Select } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { X } from 'lucide-react';
import { useApi, type At } from './api';
import { when } from './phrases';
import { exactly, span, weekday, zones } from './time';
import { Field, Picks, Plain, Wrong } from './ui';
import { useWords } from './words';

type Kind = 'daily' | 'weekly' | 'monthly' | 'again' | 'cron';
const whole = (text: string, least: number, most: number) => Math.min(most, Math.max(least, Math.trunc(Number(text)) || least));

/** When something comes again, in plain words. The line of cron stays there for those who want it. */
export function Time({ at, cron, panel, zone: shown, onChange }: { at: At; cron: string; panel: string; zone: string; onChange: (at: At) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const kind: Kind = at.kind === 'minutes' || at.kind === 'hours' ? 'again' : at.kind;
    const times = 'times' in at ? at.times : ['04:00'];
    const zone = at.kind === 'cron' ? shown : at.zone;
    const complete = at.kind === 'cron' ? at.cron.trim().split(/\s+/).length === 5 : !('times' in at) || (at.times.length > 0 && at.times.every(Boolean));
    const next = useQuery({ queryKey: api.key('times', JSON.stringify(at)), queryFn: () => api.post<{ times: number[]; cron: string; words: At }>('/times', { at }), enabled: complete, placeholderData: (before) => before, staleTime: 30_000, retry: false });
    const make: Record<Kind, () => At> = {
        daily: () => ({ kind: 'daily', times, zone }),
        weekly: () => ({ kind: 'weekly', days: [1], times, zone }),
        monthly: () => ({ kind: 'monthly', day: 1, times, zone }),
        again: () => ({ kind: 'hours', every: 6, minute: 0, zone }),
        cron: () => ({ kind: 'cron', cron: next.data?.cron ?? cron, zone: panel }),
    };
    const pauses = [5, 10, 15, 20, 30, 60, 120, 180, 240, 360, 480, 720];
    const pause = at.kind === 'minutes' ? at.every : at.kind === 'hours' ? at.every * 60 : 60;
    return (
        <>
            <Picks one label={t('at.word')} picked={[kind]} options={(['daily', 'weekly', 'monthly', 'again', 'cron'] as const).map((value) => ({ value, label: t(`at.pick_${value}`) }))} onPick={(to) => to !== kind && onChange(make[to]())} />
            {at.kind === 'weekly' && (
                <Picks label={t('at.days')} picked={at.days} options={[1, 2, 3, 4, 5, 6, 0].map((day) => ({ value: day, label: weekday(day, locale, 'short') }))} onPick={(day) => onChange({ ...at, days: at.days.includes(day) ? (at.days.length > 1 ? at.days.filter((one) => one !== day) : at.days) : [...at.days, day].sort() })} />
            )}
            {(at.kind === 'monthly' || at.kind === 'minutes' || at.kind === 'hours') && (
                <div className='plnr-fields'>
                    {at.kind === 'monthly' && <Field label={t('at.day')}>{(id) => <Select id={id} value={at.day} options={[...Array.from({ length: 28 }, (_, day) => ({ value: day + 1, label: String(day + 1) })), { value: 0, label: t('at.last_day') }]} onChange={(day) => onChange({ ...at, day: Number(day) })} />}</Field>}
                    {at.kind !== 'monthly' && <Field label={t('at.every')}>{(id) => <Select id={id} value={pause} options={pauses.map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(value) => onChange(Number(value) < 60 ? { kind: 'minutes', every: Number(value), zone } : { kind: 'hours', every: Number(value) / 60, minute: at.kind === 'hours' ? at.minute : 0, zone })} />}</Field>}
                    {at.kind === 'hours' && <Field label={t('at.minute')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={0} max={59} defaultValue={at.minute} onChange={(event) => onChange({ ...at, minute: whole(event.target.value, 0, 59) })} />}</Field>}
                </div>
            )}
            {'times' in at && (
                <div className='plnr-times' role='group' aria-label={t('at.times')}>
                    {at.times.map((time, place) => (
                        <span key={place} className='plnr-time'>
                            <Input type='time' aria-label={t('at.time', { number: place + 1 })} value={time} onChange={(event) => onChange({ ...at, times: at.times.map((one, other) => (other === place ? event.target.value.slice(0, 5) : one)) })} />
                            {at.times.length > 1 && <Plain label={t('at.time_away', { number: place + 1 })} onClick={() => onChange({ ...at, times: at.times.filter((_, other) => other !== place) })}><X aria-hidden /></Plain>}
                        </span>
                    ))}
                    {at.times.length < 12 && <button type='button' className='plnr-link' onClick={() => onChange({ ...at, times: [...at.times, ''] })}>{t('at.time_more')}</button>}
                </div>
            )}
            {at.kind === 'cron' ? (
                <Field label={t('at.line')} help={t('at.line_help', { zone: panel })}>{(id, about) => <Input id={id} aria-describedby={about} dir='ltr' className='plnr-code' maxLength={100} spellCheck={false} autoComplete='off' value={at.cron} onChange={(event) => onChange({ ...at, cron: event.target.value })} />}</Field>
            ) : (
                <div className='plnr-zone'><Field label={t('zone')}>{(id) => <Select id={id} value={at.zone} options={zones(at.zone).map((one) => ({ value: one, label: one }))} onChange={(to) => onChange({ ...at, zone: String(to) })} />}</Field></div>
            )}
            <div className='plnr-next' aria-live='polite' aria-busy={next.isFetching}>
                {next.error ? <Wrong error={next.error} /> : next.data && (
                    <>
                        {at.kind === 'cron' && next.data.words.kind !== 'cron' && <p className='plnr-sentence'>{when(t, next.data.words, locale)}</p>}
                        <p className='plnr-label'>{t('at.next')}</p>
                        <ul>{next.data.times.map((time) => <li key={time}>{exactly(time, locale, zone)}</li>)}</ul>
                        {at.kind !== 'cron' && <p className='plnr-quiet'>{t('at.is_line', { zone: panel, cron: `\u2066${next.data.cron}\u2069` })}</p>}
                    </>
                )}
            </div>
        </>
    );
}
