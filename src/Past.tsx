import { Button, bytesToString, Card, Select, Switch } from '@pterodactyl/sdk';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { useApi, type About, type Run, type Schedule } from './api';
import { apart, clock, exactly, lasted } from './time';
import { Dot, Field, Pending, type Tone } from './ui';
import { useWords } from './words';

export const runTone = (run: Pick<Run, 'status'>): Tone => ({ running: 'busy', done: 'good', failed: 'bad', stopped: 'warn', skipped: 'off' } as const)[run.status];

/** Why something did not work, in a sentence. */
export function why(t: ReturnType<typeof useWords>['t'], run: { note: string | null; detail?: string | null }): string | null {
    if (!run.note) return null;
    const words = t(`notes.${run.note}`);
    // The number of a planned work says nothing to a reader; a message of the panel does.
    return run.detail && !/^\d+$/.test(run.detail) ? `${words} ${apart(run.detail)}` : words;
}

export function RunSteps({ run, zone }: { run: Run; zone: string }) {
    const { t, locale } = useWords();
    const reason = why(t, run);
    return (
        <div className='plnr-form'>
            {reason && <p className='plnr-sentence'>{reason}</p>}
            {run.steps.length > 0 && (
                <ol className='plnr-steps-done'>
                    {run.steps.map((step, n) => (
                        <li key={n}>
                            <Dot tone={step.note || step.good === false ? 'bad' : step.done === null ? 'busy' : 'good'} />
                            <div>
                                <p>
                                    {step.does === 'command' ? t('step.command_text', { text: apart(step.say) }) : step.does === 'power' ? t(`step.${step.say || 'restart'}`) : t(`step.${step.does}`)}
                                    <span className='plnr-took plnr-quiet'>{clock(step.at, zone)}{step.done ? `, ${lasted(step.done - step.at, locale)}` : ''}{step.good && step.bytes ? `, ${bytesToString(step.bytes)}` : ''}</span>
                                </p>
                                {step.note && <p className='plnr-quiet'>{t(`notes.${step.note}`)}{step.may_fail ? ` ${t('past.went_on')}` : ''}</p>}
                                {step.good === false && <p className='plnr-quiet'>{t('notes.backup')}</p>}
                                {step.done === null && <p className='plnr-quiet'>{t('past.backup_busy')}</p>}
                            </div>
                        </li>
                    ))}
                </ol>
            )}
            {run.end !== null && run.status !== 'skipped' && <p className='plnr-quiet'>{t('past.took', { span: lasted(run.end - run.at, locale) })}</p>}
        </div>
    );
}

export function Past({ about, zone }: { about: About; zone: string }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [schedule, setSchedule] = useState(0);
    const [trouble, setTrouble] = useState(false);
    const all = useQuery({ queryKey: api.key('schedules'), queryFn: () => api.get<{ schedules: Schedule[] }>('/schedules') });
    const { data, error, refetch, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
        queryKey: api.key('history', schedule, trouble),
        queryFn: ({ pageParam }) => api.get<{ runs: Run[]; more: boolean }>('/history', { ...(schedule ? { schedule } : {}), ...(trouble ? { trouble: 1 } : {}), ...(pageParam ? { before: pageParam } : {}) }),
        initialPageParam: 0,
        getNextPageParam: (last) => (last.more ? last.runs.at(-1)?.id : undefined),
        refetchInterval: 30_000,
    });
    const runs = data?.pages.flatMap((page) => page.runs) ?? [];
    return (
        <Card title={t('past.title')}>
            <div className='plnr-form'>
                <p className='plnr-quiet'>{t('past.about', { days: about.days })}</p>
                <div className='plnr-fields'>
                    <Field label={t('past.which')}>{(id) => <Select id={id} value={schedule} options={[{ value: 0, label: t('past.all') }, ...(all.data?.schedules ?? []).map((one) => ({ value: one.id, label: one.name }))]} onChange={(id) => setSchedule(Number(id))} />}</Field>
                    <Switch label={t('past.trouble')} checked={trouble} onChange={setTrouble} />
                </div>
                {!data ? <Pending error={error} again={() => void refetch()} /> : !runs.length ? <p className='plnr-none'>{t(trouble ? 'past.no_trouble' : 'past.none')}</p> : (
                    <div>
                        {runs.map((run) => (
                            <div key={run.id} className='plnr-run'>
                                <details>
                                    <summary>
                                        <span>
                                            <span className='plnr-run-head'>
                                                <Dot tone={runTone(run)} />
                                                <span className='plnr-run-status'>{t(`run.${run.status}`)}</span>
                                                <bdi>{run.name}</bdi>
                                                <span className='plnr-quiet'>{exactly(run.at, locale, zone)}{run.hand ? `, ${t('past.hand')}` : ''}</span>
                                            </span>
                                            {why(t, run) && <span className='plnr-run-why plnr-quiet'>{why(t, run)}</span>}
                                        </span>
                                        <ChevronDown aria-hidden />
                                    </summary>
                                    <RunSteps run={{ ...run, note: null }} zone={zone} />
                                </details>
                            </div>
                        ))}
                    </div>
                )}
                {hasNextPage && <Button isSecondary color='grey' isLoading={isFetchingNextPage} onClick={() => void fetchNextPage()}>{t('past.more')}</Button>}
            </div>
        </Card>
    );
}
