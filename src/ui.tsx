import { Button, cn, Dialog, Spinner } from '@pterodactyl/sdk';
import { ChevronLeft } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type ComponentProps, type ReactNode } from 'react';
import { row } from './time';
import { useWords } from './words';

/** Loading and "did not work", the same everywhere. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t, problem } = useWords();
    return error ? (
        <div role='alert' className='plnr-problem'>
            <p>{problem(error)}</p>
            <Button isSecondary color='grey' onClick={again}>
                {t('again')}
            </Button>
        </div>
    ) : (
        <Waiting />
    );
}

export const Waiting = () => (
    <div className='plnr-waiting'>
        <Spinner />
    </div>
);

export const Wrong = ({ error }: { error: unknown }) => {
    const { problem } = useWords();
    return error ? (
        <p role='alert' className='plnr-wrong'>
            {problem(error)}
        </p>
    ) : null;
};

export type Tone = 'good' | 'save' | 'bad' | 'warn' | 'busy' | 'off' | 'work';

/** A small dot in front of a word. The word says it, the colour only helps. */
export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={cn('plnr-dot', `plnr-dot-${tone}`)} />;

/** Something to think about before it is saved. */
export const Risk = ({ children }: { children: string }) => (
    <span className='plnr-risk'>
        <Dot tone='warn' /> {children}
    </span>
);

/** A button that is only its sign, without a box around it. */
export const Plain = ({ label, className, ...rest }: { label: string } & ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button type='button' aria-label={label} title={label} className={cn('plnr-plain', className)} {...rest} />
);

export function Field({ label, help, wrong, wide, children }: { label: string; help?: ReactNode; wrong?: ReactNode; wide?: boolean; children: (id: string, described: string | undefined) => ReactNode }) {
    const id = useId();
    const about = help ? `${id}-about` : undefined;
    return (
        <div className={cn('plnr-field', wide && 'plnr-field-wide')}>
            <label htmlFor={id}>{label}</label>
            {children(id, about)}
            {wrong}
            {about && (
                <p id={about} className='plnr-quiet'>
                    {help}
                </p>
            )}
        </div>
    );
}

/** One or several of a few, as small buttons. The chosen ones have the edge in the accent colour. */
export function Picks<T extends string | number>({ label, options, picked, onPick, one }: { label: string; options: { value: T; label: string; disabled?: boolean; why?: string }[]; picked: T[]; onPick: (value: T) => void; one?: boolean }) {
    const { locale } = useWords();
    // Not in a title: that would be there for a mouse only.
    const reasons = [...new Set(options.flatMap((option) => (option.disabled && option.why ? [option.why] : [])))];
    const about = useId();
    return (
        <>
        <div aria-describedby={reasons.length ? about : undefined} role={one ? 'radiogroup' : 'group'} aria-label={label} className='plnr-picks'>
            {options.map(({ value, label, disabled }) => {
                const on = picked.includes(value);
                return (
                    <button key={value} type='button' {...(one ? { role: 'radio', 'aria-checked': on } : { 'aria-pressed': on })} data-on={on || undefined} disabled={disabled} onClick={() => onPick(value)}>
                        {label}
                    </button>
                );
            })}
        </div>
        {reasons.length > 0 && (
            <p id={about} className='plnr-quiet'>
                {reasons.map((why) => `${row(options.filter((option) => option.disabled && option.why === why).map((option) => option.label), locale)}: ${why}`).join(' ')}
            </p>
        )}
        </>
    );
}

/** What has to be written is asked for at once, not only when it is saved. */
export function useEmpty(value: string) {
    const { t } = useWords();
    const [seen, setSeen] = useState(false);
    const empty = seen && value.trim() === '';
    return { props: { onBlur: () => setSeen(true), onInput: () => setSeen(true), 'aria-invalid': empty || undefined }, wrong: empty ? <p role='alert' className='plnr-wrong'>{t('stops.text')}</p> : null };
}

/** A dialog of the panel in the direction of the language. */
export function Box({ children, title, description, ...rest }: ComponentProps<typeof Dialog>) {
    const { dir } = useWords();
    return (
        <Dialog title={<span dir={dir} className='plnr-turn'>{title}</span>} description={description && <span dir={dir} className='plnr-turn'>{description}</span>} {...rest}>
            <div dir={dir} className='plnr-dialog'>{children}</div>
        </Dialog>
    );
}

/** What opens in place of a list: a way back above it, and the heading takes the focus. */
export function Sheet({ title, about, back, onBack, children }: { title: string; about?: ReactNode; back: string; onBack: () => void; children: ReactNode }) {
    const top = useRef<HTMLHeadingElement>(null);
    useEffect(() => { top.current?.focus({ preventScroll: true }); }, []);
    return (
        <div className='plnr-page plnr-sheet'>
            <button type='button' className='plnr-back' onClick={onBack}>
                <ChevronLeft aria-hidden /> {back}
            </button>
            <header className='plnr-head'>
                <h1 ref={top} tabIndex={-1}>{title}</h1>
                {about && <p className='plnr-quiet'>{about}</p>}
            </header>
            {children}
        </div>
    );
}

export function Pages({ page, pages, onPage }: { page: number; pages: number; onPage: (page: number) => void }) {
    const { t } = useWords();
    return pages > 1 ? (
        <nav className='plnr-acts' aria-label={t('pages.word')}>
            <Button isSecondary color='grey' disabled={page <= 1} onClick={() => onPage(page - 1)}>{t('pages.before')}</Button>
            <span className='plnr-quiet plnr-numbers'>{t('pages.of', { page, pages })}</span>
            <Button isSecondary color='grey' disabled={page >= pages} onClick={() => onPage(page + 1)}>{t('pages.next')}</Button>
        </nav>
    ) : null;
}

/** Asks before something that cannot be taken back. */
export function Ask({ open, onClose, title, about, yes, danger, busy, error, onYes }: { open: boolean; onClose: () => void; title: string; about: string; yes: string; danger?: boolean; busy: boolean; error: unknown; onYes: () => void }) {
    const { t } = useWords();
    return (
        <Box open={open} onClose={onClose} title={title} description={about}>
            <Wrong error={error} />
            <div className='plnr-ends'>
                <Button isSecondary color='grey' onClick={onClose}>{t('close')}</Button>
                <Button color={danger ? 'red' : undefined} isLoading={busy} disabled={busy} onClick={onYes}>{yes}</Button>
            </div>
        </Box>
    );
}

/** Whether there is room for more than one column. */
export function useNarrow(): boolean {
    const [narrow, setNarrow] = useState(() => matchMedia('(max-width: 720px)').matches);
    useEffect(() => {
        const asked = matchMedia('(max-width: 720px)');
        const change = () => setNarrow(asked.matches);
        asked.addEventListener('change', change);
        return () => asked.removeEventListener('change', change);
    }, []);
    return narrow;
}
