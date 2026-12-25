import { useEffect, type ReactNode } from 'react';
import { useAddress } from './address';
import { useWords } from './words';

/** The parts of the page. Which one is open stands in the address, so the back button of the browser leads to the one before. */
export function Tabs({ label, tabs }: { label: string; tabs: { id: string; show: boolean; view: () => ReactNode }[] }) {
    const { t } = useWords();
    const [read, go] = useAddress();
    const open = tabs.filter((one) => one.show);
    const part = open.find((one) => one.id === read('part')) ?? open[0]!;
    // On a phone the tabs scroll sideways.
    // In braces: newer browsers answer with a promise, and React would take what an effect returns for its clean-up.
    useEffect(() => { void document.getElementById(`plnr-tab-${part.id}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }, [part.id]);
    const to = (id: string) => go({ part: id === open[0]!.id ? '' : id, open: '', look: '', day: '' });
    return (
        <>
            <div role='tablist' aria-label={label} className='plnr-tabs'>
                {open.map(({ id }, n) => (
                    <button
                        key={id}
                        type='button'
                        role='tab'
                        id={`plnr-tab-${id}`}
                        aria-selected={part.id === id}
                        aria-controls='plnr-part'
                        tabIndex={part.id === id ? 0 : -1}
                        className='plnr-tab'
                        onClick={() => to(id)}
                        onKeyDown={(event) => {
                            const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                            const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                            if (!step) return;
                            const next = open[(n + step + open.length) % open.length]!;
                            to(next.id);
                            document.getElementById(`plnr-tab-${next.id}`)?.focus();
                        }}
                    >
                        {t(`tabs.${id}`)}
                    </button>
                ))}
            </div>
            <div key={part.id} id='plnr-part' role='tabpanel' aria-labelledby={`plnr-tab-${part.id}`} className='plnr-page'>
                {part.view()}
            </div>
        </>
    );
}
