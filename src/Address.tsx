import { Button, Input, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useApi } from './api';
import { ago } from './time';
import { Box, Field, Pending, Wrong } from './ui';
import { useWords } from './words';

type Link = { link: { url: string; made: number; used: number | null } | null };

/** The calendar as an address other calendar programs can follow. */
export function Address({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const key = api.key('link');
    const { data, error, refetch } = useQuery({ queryKey: key, queryFn: () => api.get<Link>('/link'), enabled: open });
    const set = useMutation({ mutationFn: (make: boolean) => (make ? api.post<Link>('/link') : api.remove<Link>('/link')), onSuccess: (link, make) => { client.setQueryData(key, link); toast.success(t(make ? 'address.made' : 'address.gone')); } });
    const copy = async (url: string) => {
        try {
            await navigator.clipboard.writeText(url);
            toast.success(t('address.copied'));
        } catch {
            toast.error(t('address.by_hand'));
        }
    };
    return (
        <Box open={open} onClose={onClose} title={t('address.word')} description={t('address.about')}>
            {!data ? <Pending error={error} again={() => void refetch()} /> : (
                <div className='plnr-form'>
                    {data.link && (
                        <>
                            <Field label={t('address.url')} help={data.link.used ? t('address.used', { when: ago(data.link.used, locale) }) : t('address.unused')}>
                                {(id, about) => <Input id={id} aria-describedby={about} readOnly dir='ltr' value={data.link!.url} onFocus={(event) => event.target.select()} />}
                            </Field>
                            <p className='plnr-quiet'>{t('address.secret')}</p>
                        </>
                    )}
                    <Wrong error={set.error} />
                    <div className='plnr-ends'>
                        {data.link && <Button isSecondary color='grey' disabled={set.isPending} onClick={() => set.mutate(false)}>{t('address.end')}</Button>}
                        <Button isSecondary={!!data.link} color={data.link ? 'grey' : undefined} disabled={set.isPending} onClick={() => set.mutate(true)}>{t(data.link ? 'address.renew' : 'address.make')}</Button>
                        {data.link && <Button onClick={() => void copy(data.link!.url)}>{t('address.copy')}</Button>}
                    </div>
                </div>
            )}
        </Box>
    );
}
