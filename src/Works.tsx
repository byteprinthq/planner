import { Button, Card } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useAddress } from './address';
import { useApi, type About, type Part, type Work } from './api';
import { stepSays } from './phrases';
import { apart, clock, exactly, lasted, span } from './time';
import { Ask, Dot, Pending, Wrong, type Tone } from './ui';
import { WorkForm } from './WorkForm';
import { useWords } from './words';

export const workTone = (status: Work['status']): Tone => ({ planned: 'work', running: 'busy', held: 'bad', stopping: 'busy', done: 'good', cancelled: 'off' } as const)[status];
export const OPEN: Work['status'][] = ['planned', 'running', 'held', 'stopping'];

export function Works({ about, zone }: { about: About; zone: string }) {
    const { t } = useWords();
    const api = useApi();
    const [read, go] = useAddress();
    const { data, error, refetch } = useQuery({ queryKey: api.key('works'), queryFn: () => api.get<{ works: Work[] }>('/works'), refetchInterval: ({ state }) => (state.data?.works.some((one) => one.status === 'running' || one.status === 'stopping') ? 4_000 : 30_000) });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const open = read('open');
    const may = about.rights.includes('ext.planner.work');
    const one = data.works.find((work) => String(work.id) === open);
    if (may && (open === 'new' || (one && one.status === 'planned' && one.steps))) return <WorkForm key={open} one={one ?? null} zone={zone} rights={about.rights} say={about.say} backups={about.backups} onClose={() => go({ open: '' })} />;
    const [now, over] = [data.works.filter((work) => OPEN.includes(work.status)), data.works.filter((work) => !OPEN.includes(work.status))];
    const own = now.filter((work) => !work.all).length;
    return (
        <div className='plnr-page'>
            <Card title={t('works.title')}>
                <div className='plnr-form'>
                    <p className='plnr-quiet'>{t('works.about')}</p>
                    {may && (own < about.works ? <div className='plnr-acts'><Button onClick={() => go({ open: 'new' })}>{t('works.new')}</Button></div> : <p className='plnr-quiet'>{t(about.works ? 'works.enough' : 'works.closed', { most: about.works })}</p>)}
                    {now.length ? <ul className='plnr-rows'>{now.map((work) => <Row key={work.id} one={work} about={about} zone={zone} onEdit={() => go({ open: String(work.id) })} />)}</ul> : <p className='plnr-none'>{t('works.none')}</p>}
                </div>
            </Card>
            {over.length > 0 && <Card title={t('works.over')}><ul className='plnr-rows'>{over.map((work) => <Row key={work.id} one={work} about={about} zone={zone} />)}</ul></Card>}
        </div>
    );
}

/** When it is, how it stands and what holds it, in one or two lines. */
export function Standing({ one, zone }: { one: Work; zone: string }) {
    const { t, locale } = useWords();
    const note = one.status === 'held' || one.status === 'cancelled' ? (one.part?.note ?? one.note) : one.part?.status === 'held' ? one.part.note : null;
    return (
        <>
            <p className='plnr-row-times plnr-quiet'>
                <span className='plnr-run-head'><Dot tone={workTone(one.status)} /> <span className='plnr-run-status'>{t(`work.${one.status}`)}</span></span>
                <span>{one.began !== null && one.status !== 'planned' ? t('works.began', { when: exactly(one.began, locale, zone) }) : exactly(one.start, locale, zone)}</span>
                <span>{one.ended !== null && one.began !== null ? t('past.took', { span: lasted(one.ended - one.began, locale) }) : t('details.about', { span: span(one.minutes * 60, locale) })}</span>
            </p>
            {note && <p className='plnr-stopped'>{t(`notes.${note}`)}</p>}
        </>
    );
}

/** The steps of a plan, with where a server stands in them. */
export function Steps({ one, part, zone }: { one: Work; part?: Part | null; zone: string }) {
    const { t, locale } = useWords();
    return (
        <ol className='plnr-steps-done'>
            {(one.steps ?? []).map((step, n) => {
                const now = part && part.step === n && (part.status === 'busy' || part.status === 'held');
                const done = part?.log?.[n];
                const over = !!part && (part.step ?? 0) > n;
                return (
                    <li key={n}>
                        <Dot tone={now ? (part.status === 'held' ? 'bad' : 'busy') : over ? (done?.good === false ? 'warn' : 'good') : 'off'} />
                        <div>
                            <p>{stepSays(t, step, locale)}{over && done && <span className='plnr-took plnr-quiet'>{clock(done.at, zone)}</span>}</p>
                            {over && done?.note && <p className='plnr-quiet'>{t(`notes.${done.note}`)}</p>}
                        </div>
                    </li>
                );
            })}
        </ol>
    );
}

/** What can be done with work as it stands now. */
export function acts(one: Work, note: string | null): string[] {
    if (one.status === 'planned') return ['begin', 'off'];
    if (one.status === 'running') return ['off'];
    if (one.status !== 'held') return [];
    return note === 'wait' || note === 'missed' || note === 'overlap' ? ['go', 'off'] : ['again', 'skip', 'leave', 'off'];
}

export function Act({ one, what, parts, onDone }: { one: Work; what: string; parts?: number[]; onDone?: (work: Work) => void }) {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const [ask, setAsk] = useState(false);
    const act = useMutation({ mutationFn: () => api.post<Work>(`/works/${one.id}/${what}`, parts ? { parts } : {}), onSuccess: (work) => { setAsk(false); onDone?.(work); }, onSettled: () => client.invalidateQueries({ queryKey: api.key() }) });
    // Beginning, ending and leaving something out are asked about; going on is not.
    const asks = what === 'begin' || what === 'off' || what === 'skip' || what === 'leave';
    return (
        <>
            <Button isSecondary={what !== 'go' && what !== 'again'} color={what === 'go' || what === 'again' ? undefined : 'grey'} isLoading={act.isPending && !ask} disabled={act.isPending} onClick={() => (asks ? setAsk(true) : act.mutate())}>{t(`works.${what}`)}</Button>
            {!asks && <Wrong error={act.error} />}
            {asks && <Ask open={ask} onClose={() => setAsk(false)} title={`${t(`works.${what}`)}: ${apart(one.title)}`} about={t(what === 'off' && one.status !== 'planned' ? 'works.off_running' : `works.${what}_about`)} yes={t(`works.${what}`)} danger={what === 'off'} busy={act.isPending} error={act.error} onYes={() => act.mutate()} />}
        </>
    );
}

function Row({ one, about, zone, onEdit }: { one: Work; about: About; zone: string; onEdit?: () => void }) {
    const { t } = useWords();
    const mine = !one.all && about.rights.includes('ext.planner.work');
    return (
        <li className='plnr-row plnr-work'>
            <div className='plnr-row-text'>
                <h3 className='plnr-row-name'><bdi>{one.title}</bdi></h3>
                {one.about && <p className='plnr-sentence plnr-lines'><bdi>{one.about}</bdi></p>}
                <Standing one={one} zone={zone} />
                {one.all && <p className='plnr-quiet'>{t('works.by_admin')}</p>}
                {one.part?.off && one.status !== 'planned' && OPEN.includes(one.status) && <p className='plnr-quiet'>{t('works.is_off')}</p>}
                {one.steps && (
                    <details className='plnr-how' open={one.status === 'running' || one.status === 'held' || undefined}>
                        <summary>{t('works.steps')}</summary>
                        <Steps one={one} part={one.part} zone={zone} />
                    </details>
                )}
            </div>
            {mine && OPEN.includes(one.status) && (
                <div className='plnr-acts'>
                    {one.status === 'planned' && onEdit && <Button isSecondary color='grey' onClick={onEdit}>{t('change')}</Button>}
                    {acts(one, one.part?.note ?? one.note).map((what) => <Act key={what} one={one} what={what} />)}
                </div>
            )}
        </li>
    );
}
