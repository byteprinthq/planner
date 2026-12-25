import { Button, Card, Input } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { X } from 'lucide-react';
import { useDeferredValue, useState } from 'react';
import { useAddress } from './address';
import { useApi, type OwnerAbout, type Part, type Work } from './api';
import { Dot, Field, Pages, Pending, Picks, Plain, Sheet, type Tone } from './ui';
import { WorkForm, type Chosen } from './WorkForm';
import { useWords } from './words';
import { Act, acts, OPEN, Standing, Steps } from './Works';

const partTone = (part: Part): Tone => ({ ready: 'off', busy: 'busy', held: 'bad', done: 'good', out: 'off' } as const)[part.status];

export function OwnerWorks({ about, zone }: { about: OwnerAbout; zone: string }) {
    const { t } = useWords();
    const api = useApi();
    const [read, go] = useAddress();
    const open = read('open');
    const [over, setOver] = useState(false);
    const { data, error, refetch } = useQuery({ queryKey: api.key('works', over), queryFn: () => api.get<{ works: Work[] }>('/works', over ? { over: 1 } : {}), refetchInterval: 10_000, enabled: !open });
    if (open === 'new' && about.steers) return <Form about={about} zone={zone} one={null} onClose={() => go({ open: '' })} onSaved={(work) => go({ open: String(work.id) }, true)} />;
    if (/^\d+$/.test(open)) return <One key={open} id={open} about={about} zone={zone} edit={read('edit') === '1'} />;
    return (
        <Card title={t('works.title')}>
            <div className='plnr-form'>
                <p className='plnr-quiet'>{t('works.about_admin')}</p>
                {about.steers && <div className='plnr-acts'><Button onClick={() => go({ open: 'new' })}>{t('works.new')}</Button></div>}
                <Picks one label={t('works.title')} picked={[over ? 'over' : 'open']} options={(['open', 'over'] as const).map((value) => ({ value, label: t(`works.${value === 'open' ? 'coming' : 'over'}`) }))} onPick={(value) => setOver(value === 'over')} />
                {!data ? <Pending error={error} again={() => void refetch()} /> : data.works.length ? (
                    <ul className='plnr-rows'>
                        {data.works.map((work) => (
                            <li key={work.id} className='plnr-row plnr-rule'>
                                <div className='plnr-row-text'>
                                    <h3 className='plnr-row-name'><bdi>{work.title}</bdi></h3>
                                    <Standing one={work} zone={zone} />
                                    <p className='plnr-quiet'>{work.server_name ? <bdi>{work.server_name}</bdi> : t('works.count', { count: Object.values(work.counts ?? {}).reduce((sum, count) => sum + (count ?? 0), 0) })}, <bdi>{work.by}</bdi></p>
                                </div>
                                <div className='plnr-row-acts'><Button isSecondary color='grey' onClick={() => go({ open: String(work.id) })}>{t('spread.open')}</Button></div>
                            </li>
                        ))}
                    </ul>
                ) : <p className='plnr-none'>{t(over ? 'works.none_over' : 'works.none')}</p>}
            </div>
        </Card>
    );
}

function One({ id, about, zone, edit }: { id: string; about: OwnerAbout; zone: string; edit: boolean }) {
    const { t } = useWords();
    const api = useApi();
    const [, go] = useAddress();
    const [page, setPage] = useState(1);
    const { data, error, refetch } = useQuery({ queryKey: api.key('work', id, page), queryFn: () => api.get<Work>(`/works/${id}`, { page }), placeholderData: (before) => before, refetchInterval: ({ state }) => (['running', 'stopping'].includes(state.data?.status ?? '') ? 3_000 : 20_000) });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const mine = data.all && about.steers;
    if (edit && mine && data.status === 'planned') return <Form about={about} zone={zone} one={data} onClose={() => go({ edit: '' })} />;
    const counts = data.counts ?? {};
    const held = data.parts?.filter((part) => part.status === 'held') ?? [];
    const waits = data.status === 'held' && ['wait', 'missed', 'overlap'].includes(data.note ?? '');
    return (
        <Sheet title={data.title} about={data.about || undefined} back={t('works.title')} onBack={() => go({ open: '', edit: '' })}>
            <Card>
                <div className='plnr-form'>
                    <Standing one={data} zone={zone} />
                    <p className='plnr-row-times plnr-quiet plnr-numbers'>
                        {(['ready', 'busy', 'held', 'done', 'out'] as const).filter((status) => counts[status]).map((status) => <span key={status}>{t(`part.${status}`)}: {counts[status]}</span>)}
                    </p>
                    {!!data.silent && <p className='plnr-risk'>{t('works.silent', { count: data.silent })}</p>}
                    {about.steers && (
                        <div className='plnr-acts'>
                            {mine && data.status === 'planned' && <Button isSecondary color='grey' onClick={() => go({ edit: '1' })}>{t('change')}</Button>}
                            {acts(data, waits ? data.note : 'trouble').filter((what) => mine || what === 'off').map((what) => <Act key={what} one={data} what={what} />)}
                        </div>
                    )}
                </div>
            </Card>
            <Card title={t('works.steps')}><Steps one={data} zone={zone} /></Card>
            <Card title={t('owner.servers')}>
                <div className='plnr-form'>
                    <ul className='plnr-rows'>
                        {data.parts?.map((part) => (
                            <li key={part.id} className='plnr-row plnr-work'>
                                <div className='plnr-row-text'>
                                    <p className='plnr-run-head'><Dot tone={partTone(part)} /> <bdi className='plnr-row-name'>{part.name}</bdi> <span className='plnr-quiet'>{t(`part.${part.status}`)}{part.status === 'busy' || part.status === 'held' ? `, ${t('works.at_step', { number: (part.step ?? 0) + 1 })}` : ''}</span></p>
                                    {part.note && <p className='plnr-quiet'>{t(`notes.${part.note}`)}</p>}
                                    {part.off && OPEN.includes(data.status) && <p className='plnr-quiet'>{t('works.is_off')}</p>}
                                    {(part.log?.length ?? 0) > 0 && <details className='plnr-how'><summary>{t('works.done')}</summary><Steps one={data} part={part} zone={zone} /></details>}
                                </div>
                                {mine && part.status === 'held' && held.length > 1 && !waits && <div className='plnr-acts'>{['again', 'skip', 'leave'].map((what) => <Act key={what} one={data} what={what} parts={[part.id]} />)}</div>}
                            </li>
                        ))}
                    </ul>
                    <Pages page={page} pages={data.pages ?? 1} onPage={setPage} />
                </div>
            </Card>
        </Sheet>
    );
}

function Form({ about, zone, one, onClose, onSaved }: { about: OwnerAbout; zone: string; one: Work | null; onClose: () => void; onSaved?: (work: Work) => void }) {
    const [chosen, setChosen] = useState<Chosen>({ nodes: [], servers: one?.servers ?? [] });
    const [names, setNames] = useState<Record<number, string>>(() => Object.fromEntries((one?.parts ?? []).map((part) => [part.server, part.name])));
    const count = chosen.nodes.length ? about.nodes.filter((node) => chosen.nodes.includes(node.id)).reduce((sum, node) => sum + Number(node.servers), 0) : chosen.servers.length;
    return <WorkForm one={one} zone={zone} rights={null} backups news={about.news} count={count} servers={{ chosen, field: <Servers about={about} chosen={chosen} names={names} onChange={setChosen} onName={(id, name) => setNames((all) => ({ ...all, [id]: name }))} /> }} onClose={onClose} onSaved={onSaved} />;
}

function Servers({ about, chosen, names, onChange, onName }: { about: OwnerAbout; chosen: Chosen; names: Record<number, string>; onChange: (chosen: Chosen) => void; onName: (id: number, name: string) => void }) {
    const { t } = useWords();
    const api = useApi();
    const [way, setWay] = useState<'nodes' | 'servers'>(chosen.servers.length ? 'servers' : 'nodes');
    const [search, setSearch] = useState('');
    const wanted = useDeferredValue(search);
    const found = useQuery({ queryKey: api.key('servers', wanted), queryFn: () => api.get<{ servers: { id: number; name: string; node_id: number }[] }>('/servers', { search: wanted }), enabled: way === 'servers', placeholderData: (before) => before });
    const node = new Map(about.nodes.map((one) => [one.id, one.name]));
    return (
        <Card title={t('owner.servers')}>
            <div className='plnr-form'>
                <Picks one label={t('owner.servers')} picked={[way]} options={(['nodes', 'servers'] as const).map((value) => ({ value, label: t(`owner.by_${value}`) }))} onPick={(next) => { setWay(next); onChange({ nodes: [], servers: [] }); }} />
                {way === 'nodes' ? (
                    <Picks label={t('owner.by_nodes')} picked={chosen.nodes} options={about.nodes.map((one) => ({ value: one.id, label: t('owner.node_of', { name: one.name, count: Number(one.servers) }) }))} onPick={(id) => onChange({ servers: [], nodes: chosen.nodes.includes(id) ? chosen.nodes.filter((one) => one !== id) : [...chosen.nodes, id] })} />
                ) : (
                    <>
                        {chosen.servers.length > 0 && (
                            <ul className='plnr-chosen'>
                                {chosen.servers.slice(0, 60).map((id) => <li key={id}><bdi>{names[id] ?? id}</bdi><Plain label={t('owner.drop', { name: names[id] ?? id })} onClick={() => onChange({ nodes: [], servers: chosen.servers.filter((one) => one !== id) })}><X aria-hidden /></Plain></li>)}
                                {chosen.servers.length > 60 && <li>{t('calendar.more', { count: chosen.servers.length - 60 })}</li>}
                            </ul>
                        )}
                        <Field label={t('owner.search')}>{(id) => <Input id={id} type='search' maxLength={100} value={search} onChange={(event) => setSearch(event.target.value)} />}</Field>
                        <div className='plnr-picks plnr-long'>
                            {(found.data?.servers ?? []).filter((one) => !chosen.servers.includes(one.id)).map((one) => <button key={one.id} type='button' onClick={() => { onName(one.id, one.name); onChange({ nodes: [], servers: [...chosen.servers, one.id] }); }}><bdi>{one.name}</bdi> <span className='plnr-quiet'>{node.get(one.node_id)}</span></button>)}
                            {found.data?.servers.length === 0 && <p className='plnr-none'>{t('owner.no_servers')}</p>}
                        </div>
                    </>
                )}
            </div>
        </Card>
    );
}
