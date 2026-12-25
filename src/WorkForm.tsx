import { Button, Card, Input, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { stopOf, useApi, type Step, type StepType, type Tells, type Work } from './api';
import { stepSays } from './phrases';
import { Add, useLeave } from './Schedules';
import { moment, span, wall, zones } from './time';
import { Field, Picks, Plain, Sheet, useEmpty, Wrong } from './ui';
import { useWords } from './words';

export interface Chosen { nodes: number[]; servers: number[] }
const RIGHTS: Record<StepType, string | null> = { command: 'control.console', backup: 'backup.create', stop: 'control.stop', start: 'control.start', restart: 'control.restart', check: null, wait: null, hold: null };
const PLANS: Record<string, Step[]> = {
    restart: [{ type: 'restart' }, { type: 'check' }],
    backup: [{ type: 'stop' }, { type: 'backup' }, { type: 'start' }, { type: 'check' }],
    hands: [{ type: 'stop' }, { type: 'hold', text: '' }, { type: 'start' }, { type: 'check' }],
};

/** Planned work: for one server, or with `servers` for as many as an administrator chooses. */
export function WorkForm({ one, zone: shown, rights, say, backups, news, count, servers, onClose, onSaved }: { one: Work | null; zone: string; rights: string[] | null; say?: string | null; backups: boolean; news?: boolean; count?: number; servers?: { field: ReactNode; chosen: Chosen }; onClose: () => void; onSaved?: (work: Work) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const many = servers !== undefined;
    const may = (right: string | null) => right === null || rights === null || rights.includes(right);
    const [first] = useState(() => {
        const from = one;
        const zone = from?.zone ?? shown;
        const start = one?.start ?? Math.ceil((Date.now() / 1000 + 86_400) / 3600) * 3600;
        const tell: Tells = from?.tell ?? { console: false, minutes: [30, 10, 5, 1], text: t('tell.example'), with: null, people: true, news: false };
        const fits = PLANS.backup!.every((step) => may(RIGHTS[step.type])) && backups;
        return { title: from?.title ?? '', about: from?.about ?? '', zone, start: wall(start, zone), minutes: from?.minutes ?? 60, steps: from?.steps ?? (fits ? PLANS.backup! : [{ type: 'check' } as Step]), tell, pace: from?.pace ?? ('together' as const), at_once: from?.at_once ?? 2, quiet: from?.quiet ?? may('schedule.update') };
    });
    const [wish, setWish] = useState(first);
    const [chosen] = useState(servers?.chosen);
    const changed = JSON.stringify(wish) !== JSON.stringify(first) || (many && JSON.stringify(chosen) !== JSON.stringify(servers.chosen));
    const { leave, done } = useLeave(changed, onClose);
    const title = useEmpty(wish.title);
    const save = useMutation({
        mutationFn: () => {
            const { text, with: how, console: tells, minutes, people, news } = wish.tell;
            const body = { ...wish, start: moment(wish.start, wish.zone), mark: one?.mark, tell: { console: tells, minutes, people, news, text, with: how || null }, ...servers?.chosen };
            return one ? api.put<Work>(`/works/${one.id}`, body) : api.post<Work>('/works', body);
        },
        onSuccess: (work) => { toast.success(t('saved')); void client.invalidateQueries({ queryKey: api.key() }); done(); onSaved?.(work); },
    });
    const stop = stopOf(save.error);
    const set = (place: number, step: Step) => setWish({ ...wish, steps: wish.steps.map((other, n) => (n === place ? step : other)) });
    const turn = (place: number, to: number) => {
        const steps = [...wish.steps];
        steps.splice(to, 0, ...steps.splice(place, 1));
        setWish({ ...wish, steps });
    };
    const tell = (part: Partial<Tells>) => setWish({ ...wish, tell: { ...wish.tell, ...part } });
    // Text of commands is shown only to people who may use the console; without it this cannot be saved.
    const hidden = wish.steps.some((step) => step.hidden) || wish.tell.hidden;
    const stops = wish.steps.some((step) => step.type === 'stop');
    const lengths = [5, 10, 15, 30, 45, 60, 90, 120, 180, 240, 360, 480, 720, 1440, 2880];
    return (
        <Sheet title={t(one ? 'works.edit' : 'works.new')} back={t('works.title')} onBack={leave}>
            <Card>
                <div className='plnr-form'>
                    <Field label={t('fields.title')} help={t('fields.title_help')} wrong={title.wrong}>{(id, about) => <Input id={id} aria-describedby={about} maxLength={80} value={wish.title} onChange={(event) => setWish({ ...wish, title: event.target.value })} {...title.props} />}</Field>
                    <Field label={t('fields.about')} help={t('fields.about_help')}>{(id, about) => <TextArea id={id} aria-describedby={about} rows={3} maxLength={500} value={wish.about} onChange={(event) => setWish({ ...wish, about: event.target.value })} />}</Field>
                    <div className='plnr-fields'>
                        <Field label={t('fields.start')}>{(id) => <Input id={id} type='datetime-local' value={wish.start} onChange={(event) => setWish({ ...wish, start: event.target.value.slice(0, 16) })} />}</Field>
                        <Field label={t('fields.lasts')}>{(id) => <Select id={id} value={wish.minutes} options={[...new Set([...lengths, wish.minutes])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(minutes) => setWish({ ...wish, minutes: Number(minutes) })} />}</Field>
                        <Field label={t('zone')}>{(id) => <Select id={id} value={wish.zone} options={zones(wish.zone).map((one) => ({ value: one, label: one }))} onChange={(zone) => setWish({ ...wish, zone: String(zone) })} />}</Field>
                    </div>
                </div>
            </Card>
            {servers?.field}
            <Card title={t('works.steps')}>
                <div className='plnr-form'>
                    {!one && (
                        <div className='plnr-add'>
                            <p className='plnr-label'>{t('works.ready')}</p>
                            <div className='plnr-picks'>{Object.entries(PLANS).filter(([, steps]) => steps.every((step) => may(RIGHTS[step.type]) && (step.type !== 'backup' || backups))).map(([name, steps]) => <button key={name} type='button' data-on={JSON.stringify(steps) === JSON.stringify(wish.steps) || undefined} aria-pressed={JSON.stringify(steps) === JSON.stringify(wish.steps)} onClick={() => setWish({ ...wish, steps })}>{t(`works.plan_${name}`)}</button>)}</div>
                        </div>
                    )}
                    <ol className='plnr-steps'>
                        {wish.steps.map((step, place) => (
                            <li key={place} className='plnr-step' data-bad={stop.about?.step === place || undefined}>
                                <div className='plnr-step-head'>
                                    <span className='plnr-step-number'>{place + 1}</span>
                                    <h3>{step.type === 'command' || step.type === 'wait' || step.type === 'hold' ? t(`step.${step.type}`) : stepSays(t, step, locale)}</h3>
                                    <Plain label={t('steps.up', { number: place + 1 })} disabled={place === 0} onClick={() => turn(place, place - 1)}><ArrowUp aria-hidden /></Plain>
                                    <Plain label={t('steps.down', { number: place + 1 })} disabled={place === wish.steps.length - 1} onClick={() => turn(place, place + 1)}><ArrowDown aria-hidden /></Plain>
                                    <Plain label={t('steps.away', { number: place + 1 })} disabled={wish.steps.length === 1} onClick={() => setWish({ ...wish, steps: wish.steps.filter((_, n) => n !== place) })}><X aria-hidden /></Plain>
                                </div>
                                {step.type === 'command' && (step.hidden ? <p className='plnr-quiet'>{t('works.hidden')}</p> : <Field label={t('fields.command')}>{(id) => <Input id={id} dir='ltr' className='plnr-code' maxLength={500} spellCheck={false} autoComplete='off' value={step.text ?? ''} onChange={(event) => set(place, { ...step, text: event.target.value })} />}</Field>)}
                                {step.type === 'wait' && <div className='plnr-fields'><Field label={t('fields.minutes')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={1} max={1440} value={step.minutes || ''} onChange={(event) => set(place, { ...step, minutes: Math.trunc(Number(event.target.value)) })} />}</Field></div>}
                                {step.type === 'hold' && <Field label={t('fields.hold')} help={t('fields.hold_help')}>{(id, about) => <Input id={id} aria-describedby={about} maxLength={200} value={step.text ?? ''} onChange={(event) => set(place, { ...step, text: event.target.value })} />}</Field>}
                                {(step.type === 'check' || step.type === 'stop' || step.type === 'backup') && <p className='plnr-quiet'>{t(`step.${step.type}_about`)}</p>}
                            </li>
                        ))}
                    </ol>
                    {wish.steps.length < 20 && <Add options={(Object.keys(RIGHTS) as StepType[]).filter((type) => type !== 'backup' || backups).map((type) => ({ type, may: may(RIGHTS[type]), add: () => setWish({ ...wish, steps: [...wish.steps, type === 'command' || type === 'hold' ? { type, text: '' } : type === 'wait' ? { type, minutes: 5 } : { type }] }) }))} />}
                    {stops && !wish.steps.some((step) => step.type === 'start') && <p className='plnr-risk'>{t('works.stays_off')}</p>}
                    {many && (
                        <div className='plnr-fields'>
                            <Field label={t('fields.pace')} help={t(`pace.${wish.pace}_about`)}>{(id, about) => <Select id={id} aria-describedby={about} value={wish.pace} options={(['together', 'each'] as const).map((value) => ({ value, label: t(`pace.${value}`) }))} onChange={(pace) => setWish({ ...wish, pace: pace as 'each' })} />}</Field>
                            <Field label={t('fields.at_once')} help={t('fields.at_once_help')}>{(id, about) => <Input id={id} aria-describedby={about} type='number' inputMode='numeric' min={1} max={50} value={wish.at_once || ''} onChange={(event) => setWish({ ...wish, at_once: Math.trunc(Number(event.target.value)) })} />}</Field>
                        </div>
                    )}
                    <Switch label={t('fields.quiet')} description={t('fields.quiet_help')} checked={wish.quiet} disabled={!may('schedule.update') && !wish.quiet} onChange={(quiet) => setWish({ ...wish, quiet })} />
                </div>
            </Card>
            <Card title={t('tell.title')}>
                <div className='plnr-form'>
                    <Switch label={t('tell.people')} description={t(many ? 'tell.people_admin' : 'tell.people_about')} checked={wish.tell.people} onChange={(people) => tell({ people })} />
                    {news && <Switch label={t('tell.news')} description={t('tell.news_about')} checked={wish.tell.news} onChange={(on) => tell({ news: on })} />}
                    <Switch label={t('tell.console')} description={t(many ? 'tell.console_admin' : say ? 'tell.console_about' : 'tell.console_own')} checked={wish.tell.console} disabled={!may('control.console')} onChange={(on) => tell({ console: on, with: on && !many && !say && !wish.tell.with ? 'say {text}' : wish.tell.with })} />
                    {wish.tell.console && (
                        <div className='plnr-form plnr-in'>
                            <Picks label={t('tell.minutes')} picked={wish.tell.minutes} options={[...new Set([60, 30, 15, 10, 5, 2, 1, ...wish.tell.minutes])].sort((a, b) => b - a).map((value) => ({ value, label: span(value * 60, locale) }))} onPick={(value) => tell({ minutes: wish.tell.minutes.includes(value) ? wish.tell.minutes.filter((one) => one !== value) : [...wish.tell.minutes, value].sort((a, b) => b - a) })} />
                            <Field label={t('tell.text')} help={t('tell.text_help')}>{(id, about) => <Input id={id} aria-describedby={about} maxLength={200} value={wish.tell.text} onChange={(event) => tell({ text: event.target.value })} />}</Field>
                            {wish.tell.hidden ? <p className='plnr-quiet'>{t('works.hidden')}</p> : <Field label={t('tell.with')} help={t('tell.with_help')}>{(id, about) => <Input id={id} aria-describedby={about} dir='ltr' className='plnr-code' maxLength={100} placeholder={say ?? 'say {text}'} value={wish.tell.with ?? ''} onChange={(event) => tell({ with: event.target.value || null })} />}</Field>}
                        </div>
                    )}
                </div>
            </Card>
            {hidden && <p className='plnr-wrong'>{t('works.hidden_save')}</p>}
            {count !== undefined && <p className='plnr-quiet'>{t('works.count', { count })}</p>}
            <Wrong error={save.error} />
            <div className='plnr-ends plnr-save'>
                <Button isSecondary color='grey' onClick={leave}>{t('cancel')}</Button>
                <Button isLoading={save.isPending} disabled={save.isPending || !wish.title.trim() || !wish.start || !!hidden || (many && !servers.chosen.nodes.length && !servers.chosen.servers.length)} onClick={() => save.mutate()}>{t(one ? 'save' : 'works.plan')}</Button>
            </div>
        </Sheet>
    );
}
