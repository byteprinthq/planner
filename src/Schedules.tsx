import { Button, Card, DropdownMenu, Input, Select, Switch, TextArea, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, Ellipsis, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { useAddress } from './address';
import { stopOf, useApi, type About, type Schedule, type Task } from './api';
import { taskSays, when } from './phrases';
import { ago, exactly, list, row } from './time';
import { Time } from './Time';
import { Ask, Dot, Field, Pending, Plain, Sheet, useEmpty, Wrong } from './ui';
import { useWords } from './words';

export function Schedules({ about, zone }: { about: About; zone: string }) {
    const { t } = useWords();
    const api = useApi();
    const [read, go] = useAddress();
    const { data, error, refetch } = useQuery({ queryKey: api.key('schedules'), queryFn: () => api.get<{ schedules: Schedule[] }>('/schedules'), refetchInterval: 20_000 });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const open = read('open');
    const one = data.schedules.find((schedule) => String(schedule.id) === open);
    const may = about.rights.includes('schedule.create') && about.rights.includes('schedule.update');
    if ((open === 'new' && may) || (one && about.rights.includes('schedule.update'))) return <Editor key={open} one={one ?? null} about={about} zone={zone} onClose={() => go({ open: '' })} />;
    return (
        <Card title={t('schedules.title')}>
            <div className='plnr-form'>
                <p className='plnr-quiet'>{t('schedules.about')}</p>
                {may && <div className='plnr-acts'><Button onClick={() => go({ open: 'new' })}>{t('schedules.new')}</Button></div>}
                {data.schedules.length ? <ul className='plnr-rows'>{data.schedules.map((schedule) => <Row key={schedule.id} one={schedule} about={about} zone={zone} onEdit={() => go({ open: String(schedule.id) })} />)}</ul> : <p className='plnr-none'>{t('schedules.none')}</p>}
            </div>
        </Card>
    );
}

function Row({ one, about, zone, onEdit }: { one: Schedule; about: About; zone: string; onEdit: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const [gone, setGone] = useState(false);
    const refresh = () => client.invalidateQueries({ queryKey: api.key() });
    const act = useMutation({ mutationFn: ([what, body]: [string, object?]) => api.post(`/schedules/${one.id}/${what}`, body), onSuccess: (_, [what]) => { if (what === 'run') toast.success(t('schedules.ran')); }, onSettled: refresh });
    const remove = useMutation({ mutationFn: () => api.remove(`/schedules/${one.id}`), onSuccess: () => { setGone(false); void refresh(); } });
    const may = about.rights.includes('schedule.update');
    const drop = about.rights.includes('schedule.delete');
    return (
        <li className='plnr-row plnr-rule' data-off={!one.on || undefined}>
            <div className='plnr-state'><Switch aria-label={t('schedules.on', { name: one.name })} checked={one.on} disabled={!may || act.isPending} onChange={(on) => act.mutate(['on', { on }])} /></div>
            <div className='plnr-row-text'>
                <h3 className='plnr-row-name'><bdi>{one.name}</bdi></h3>
                <p className='plnr-sentence'>{when(t, one.at, locale)}{'times' in one.at && one.at.zone !== zone ? ` (${one.at.zone})` : ''}</p>
                <p className='plnr-quiet'>{one.tasks.length ? row(one.tasks.slice(0, 4).map((task) => taskSays(t, task)), locale) + (one.tasks.length > 4 ? ' …' : '') : t('schedules.empty')}</p>
                <p className='plnr-row-times plnr-quiet'>
                    {one.busy && !one.trouble && <span><Dot tone='busy' /> {t('run.running')}</span>}
                    {one.on && one.next !== null && !one.trouble && <span>{t('schedules.next', { when: exactly(one.next, locale, zone) })}</span>}
                    {one.last !== null && <span>{t('schedules.last', { when: ago(one.last, locale) })}{one.went === 'failed' ? `, ${t('run.failed')}` : ''}</span>}
                </p>
                {one.skipped.length > 0 && <p className='plnr-stopped'><Dot tone='off' /> {t('schedules.skipped', { when: list(one.skipped.map((at) => exactly(at, locale, zone)), locale) })}</p>}
                {(one.trouble === 'stuck' || one.trouble === 'late') && <p className='plnr-stopped'><Dot tone='bad' /> {t(`schedules.${one.trouble}`)}</p>}
                <Wrong error={act.error} />
            </div>
            <div className='plnr-row-acts'>
                {may && one.trouble === 'stuck' && <Button isSecondary color='grey' disabled={act.isPending} onClick={() => act.mutate(['release'])}>{t('schedules.release')}</Button>}
                {may && <Button isSecondary color='grey' onClick={onEdit}>{t('change')}</Button>}
                {(may || drop) && (
                    <DropdownMenu triggerClassName='plnr-plain' triggerContent={<><Ellipsis aria-hidden /><span className='plnr-hidden'>{t('more', { name: one.name })}</span></>}>
                        {may && one.on && !one.skipped.length && one.next !== null && <DropdownMenu.Item onClick={() => act.mutate(['skip'])}>{t('schedules.skip')}</DropdownMenu.Item>}
                        {may && one.skipped.length > 0 && <DropdownMenu.Item onClick={() => act.mutate(['unskip'])}>{t('schedules.unskip')}</DropdownMenu.Item>}
                        {may && one.tasks.length > 0 && !one.busy && <DropdownMenu.Item onClick={() => act.mutate(['run'])}>{t('schedules.run')}</DropdownMenu.Item>}
                        {drop && <DropdownMenu.Item danger onClick={() => setGone(true)}>{t('delete')}</DropdownMenu.Item>}
                    </DropdownMenu>
                )}
            </div>
            <Ask open={gone} onClose={() => setGone(false)} title={t('schedules.delete', { name: one.name })} about={t('schedules.delete_about')} yes={t('delete')} danger busy={remove.isPending} error={remove.error} onYes={() => remove.mutate()} />
        </li>
    );
}

/** Asks before something typed is lost, whichever way the page is left. */
export function useLeave(changed: boolean, onClose: () => void) {
    const { t } = useWords();
    const free = useRef(false);
    useNavigationBlocker(() => changed && !free.current, { message: t('leave') });
    return { leave: onClose, done: () => { free.current = true; onClose(); } };
}

type Draft = Pick<Schedule, 'name' | 'on' | 'online' | 'at' | 'tasks'>;

function Editor({ one, about, zone, onClose }: { one: Schedule | null; about: About; zone: string; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    // Kept from the moment it was opened: what comes in meanwhile must not change what somebody writes.
    const [first] = useState<Draft>(() => one ?? { name: '', on: true, online: false, at: { kind: 'daily', times: ['04:00'], zone }, tasks: [{ action: 'backup', payload: '', time_offset: 0, continue_on_failure: false }] });
    const [mark] = useState(one?.mark);
    const [wish, setWish] = useState(first);
    const { leave, done } = useLeave(JSON.stringify(wish) !== JSON.stringify(first), onClose);
    const name = useEmpty(wish.name);
    const save = useMutation({
        mutationFn: () => {
            const body = { name: wish.name, on: wish.on, online: wish.online, at: wish.at, tasks: wish.tasks, mark };
            return one ? api.put(`/schedules/${one.id}`, body) : api.post('/schedules', body);
        },
        onSuccess: () => { toast.success(t('saved')); void client.invalidateQueries({ queryKey: api.key() }); done(); },
    });
    const bad = stopOf(save.error).about?.step;
    const set = (place: number, task: Task) => setWish({ ...wish, tasks: wish.tasks.map((other, n) => (n === place ? task : other)) });
    const turn = (place: number, to: number) => {
        const tasks = [...wish.tasks];
        tasks.splice(to, 0, ...tasks.splice(place, 1));
        setWish({ ...wish, tasks });
    };
    return (
        <Sheet title={t(one ? 'schedules.edit' : 'schedules.new')} back={t('schedules.title')} onBack={leave}>
            <Card>
                <div className='plnr-form'>
                    <Field label={t('fields.name')} wrong={name.wrong}>{(id) => <Input id={id} maxLength={191} value={wish.name} onChange={(event) => setWish({ ...wish, name: event.target.value })} {...name.props} />}</Field>
                </div>
            </Card>
            <Card title={t('schedules.when')}>
                <div className='plnr-form'>
                    <Time at={wish.at} cron={one?.cron ?? '0 4 * * *'} panel={about.zone} zone={zone} onChange={(at) => setWish({ ...wish, at })} />
                    <Switch label={t('schedules.online')} description={t('schedules.online_about')} checked={wish.online} onChange={(online) => setWish({ ...wish, online })} />
                    <Switch label={t('schedules.active')} checked={wish.on} onChange={(on) => setWish({ ...wish, on })} />
                </div>
            </Card>
            <Card title={t('schedules.what')}>
                <div className='plnr-form'>
                    <ol className='plnr-steps'>
                        {wish.tasks.map((task, place) => (
                            <li key={task.id ?? `new${place}`} className='plnr-step' data-bad={bad === place || undefined}>
                                <div className='plnr-step-head'>
                                    <span className='plnr-step-number'>{place + 1}</span>
                                    <h3>{t(`step.${task.action === 'power' ? 'power' : task.action}`)}</h3>
                                    <Plain label={t('steps.up', { number: place + 1 })} disabled={place === 0} onClick={() => turn(place, place - 1)}><ArrowUp aria-hidden /></Plain>
                                    <Plain label={t('steps.down', { number: place + 1 })} disabled={place === wish.tasks.length - 1} onClick={() => turn(place, place + 1)}><ArrowDown aria-hidden /></Plain>
                                    <Plain label={t('steps.away', { number: place + 1 })} disabled={wish.tasks.length === 1} onClick={() => setWish({ ...wish, tasks: wish.tasks.filter((_, n) => n !== place) })}><X aria-hidden /></Plain>
                                </div>
                                <TaskForm task={task} first={place === 0} onChange={(next) => set(place, next)} />
                            </li>
                        ))}
                    </ol>
                    {wish.tasks.length < about.tasks && (
                        <Add
                            options={[
                                ['command', 'control.console', { action: 'command', payload: '' }],
                                ['restart', 'control.restart', { action: 'power', payload: 'restart' }],
                                ['start', 'control.start', { action: 'power', payload: 'start' }],
                                ['stop', 'control.stop', { action: 'power', payload: 'stop' }],
                                ...(about.backups ? ([['backup', 'backup.create', { action: 'backup', payload: '' }]] as const) : []),
                            ].map(([type, right, task]) => ({ type: type as string, may: about.rights.includes(right as string), add: () => setWish({ ...wish, tasks: [...wish.tasks, { time_offset: 0, continue_on_failure: false, ...(task as Pick<Task, 'action' | 'payload'>) }] }) }))}
                        />
                    )}
                </div>
            </Card>
            <Wrong error={save.error} />
            <div className='plnr-ends plnr-save'>
                <Button isSecondary color='grey' onClick={leave}>{t('cancel')}</Button>
                <Button isLoading={save.isPending} disabled={save.isPending || !wish.name.trim()} onClick={() => save.mutate()}>{t('save')}</Button>
            </div>
        </Sheet>
    );
}

export function Add({ options }: { options: { type: string; may: boolean; add: () => void }[] }) {
    const { t } = useWords();
    const open = options.filter((one) => one.may);
    return open.length ? (
        <div className='plnr-add'>
            <p className='plnr-label'>{t('steps.add')}</p>
            <div className='plnr-picks'>{open.map((one) => <button key={one.type} type='button' onClick={one.add}>{t(`step.${one.type}`)}</button>)}</div>
        </div>
    ) : null;
}

function TaskForm({ task, first, onChange }: { task: Task; first: boolean; onChange: (task: Task) => void }) {
    const { t } = useWords();
    const minutes = Math.floor(task.time_offset / 60);
    const set = (minute: number, second: number) => onChange({ ...task, time_offset: Math.min(900, Math.max(0, minute * 60 + second)) });
    return (
        <>
            {task.action === 'command' && <Field label={t('fields.command')}>{(id) => <Input id={id} dir='ltr' className='plnr-code' maxLength={1000} spellCheck={false} autoComplete='off' value={task.payload} onChange={(event) => onChange({ ...task, payload: event.target.value })} />}</Field>}
            {task.action === 'power' && <Field label={t('fields.power')}>{(id) => <Select id={id} value={task.payload} options={['restart', 'start', 'stop', 'kill'].map((value) => ({ value, label: t(`step.${value}`) }))} onChange={(payload) => onChange({ ...task, payload: String(payload) })} />}</Field>}
            {task.action === 'backup' && <Field label={t('fields.leave_out')} help={t('fields.leave_out_help')}>{(id, about) => <TextArea id={id} aria-describedby={about} dir='ltr' className='plnr-code' rows={2} maxLength={4000} value={task.payload} onChange={(event) => onChange({ ...task, payload: event.target.value })} />}</Field>}
            <div className='plnr-fields'>
                <Field label={t(first ? 'fields.wait_first' : 'fields.wait_before')}>
                    {(id) => (
                        <div className='plnr-pair'>
                            <Input id={id} type='number' inputMode='numeric' min={0} max={15} aria-label={t('fields.minutes')} value={minutes} onChange={(event) => set(Math.trunc(Number(event.target.value)) || 0, task.time_offset % 60)} />
                            <span aria-hidden className='plnr-quiet'>{t('fields.minutes')}</span>
                            <Input type='number' inputMode='numeric' min={0} max={59} aria-label={t('fields.seconds')} value={task.time_offset % 60} onChange={(event) => set(minutes, Math.min(59, Math.trunc(Number(event.target.value)) || 0))} />
                            <span aria-hidden className='plnr-quiet'>{t('fields.seconds')}</span>
                        </div>
                    )}
                </Field>
            </div>
            <Switch label={t('fields.go_on')} checked={task.continue_on_failure} onChange={(continue_on_failure) => onChange({ ...task, continue_on_failure })} />
        </>
    );
}
