import { Button, Input } from '@pterodactyl/sdk';
import type { ReactNode } from 'react';
import { useWords } from './words';

export type Tone = 'good' | 'wait' | 'bad' | 'none';
const tones: Record<Tone, string> = { good: 'bakplus:bg-success', wait: 'bakplus:bg-warning', bad: 'bakplus:bg-destructive', none: 'bakplus:bg-muted-foreground' };

export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={`bakplus-dot bakplus:inline-block bakplus:size-2 bakplus:shrink-0 bakplus:rounded-full ${tones[tone]}`} />;

/** A word above, the thing to fill in below, help under it. */
export function Field({ id, label, help, wrong, children }: { id: string; label: string; help?: string; wrong?: string | false; children: ReactNode }) {
    return (
        <div data-wrong={wrong ? '' : undefined} className='bakplus-field bakplus:grid bakplus:gap-1.5'>
            <label htmlFor={id} className='bakplus:text-sm bakplus:font-medium'>
                {label}
            </label>
            {children}
            {wrong && (
                <p id={`${id}-wrong`} role='alert' className='bakplus-stopped bakplus:text-sm'>
                    {wrong}
                </p>
            )}
            {help && (
                <p id={`${id}-help`} className='bakplus:text-sm bakplus-quiet'>
                    {help}
                </p>
            )}
        </div>
    );
}

/** A whole number. What was typed stays as it is, also when it is none, so that nothing is saved that nobody meant. */
export const Count = ({ id, label, value, wrong, onChange }: { id: string; label?: string; value: string; wrong: boolean; onChange: (value: string) => void }) => (
    <Input id={id} aria-label={label} inputMode='numeric' autoComplete='off' value={value} aria-invalid={wrong} aria-describedby={wrong ? `${id}-wrong` : undefined} onChange={(event) => onChange(event.target.value)} />
);
export const isCount = (text: string, most: number): boolean => /^\s*\d+\s*$/.test(text) && Number(text) <= most;

/** After a try that was not complete: to the first field that needs something. */
export const toFirstWrong = () => requestAnimationFrame(() => document.querySelector<HTMLElement>('.bakplus-field[data-wrong] :is(input, textarea, button)')?.focus());

/** One of a few ways, each with a sentence. The chosen one has the accent colour around it. */
export function Ways<T extends string>({ name, label, value, ways, onChange }: { name: string; label: string; value: T; ways: { value: T; label: string; about?: string; disabled?: boolean }[]; onChange: (value: T) => void }) {
    return (
        <fieldset className='bakplus-ways bakplus:grid bakplus:gap-2'>
            <legend className='bakplus:mb-2 bakplus:text-sm bakplus:font-medium'>{label}</legend>
            {ways.map((way) => (
                <label key={way.value} className='bakplus-way' data-chosen={way.value === value || undefined} data-off={way.disabled || undefined}>
                    <input type='radio' className='bakplus:sr-only' name={name} value={way.value} checked={way.value === value} disabled={way.disabled} onChange={() => onChange(way.value)} />
                    <span className='bakplus:text-sm bakplus:font-medium'>{way.label}</span>
                    {way.about && <span className='bakplus:text-sm bakplus-quiet'>{way.about}</span>}
                </label>
            ))}
        </fieldset>
    );
}

/** Why it did not work, where the person is looking: inside the dialog, which stays as it was. */
/** What went wrong stands at the end of a form, which may be out of sight below. */
export const inSight = (element: HTMLElement | null) => element?.scrollIntoView({ block: 'nearest' });

export const Stopped = ({ text }: { text: string }) =>
    text ? (
        <span key={text} ref={inSight} role='alert' className='bakplus-stopped bakplus:block bakplus:text-sm'>
            {text}
        </span>
    ) : null;

/** The only sentence that stands in the code: it is for the moment when no other can be had. */
export function Wordless({ onAgain }: { onAgain: () => void }) {
    return (
        <div role='alert' lang='en' dir='ltr' className='bakplus-problem bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:justify-between bakplus:gap-3 bakplus:text-sm'>
            <p className='bakplus:min-w-0 bakplus:grow bakplus:basis-60'>The texts of this page could not be loaded.</p>
            <Button size='small' isSecondary onClick={onAgain}>
                Try again
            </Button>
        </div>
    );
}

export function Problem({ text, busy, onAgain }: { text: string; busy?: boolean; onAgain?: () => void }) {
    const { t } = useWords();
    return (
        <div role='alert' className='bakplus-problem bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:justify-between bakplus:gap-3 bakplus:text-sm'>
            <p className='bakplus:min-w-0 bakplus:grow bakplus:basis-60'>{text}</p>
            {onAgain && (
                <Button size='small' isSecondary isLoading={busy} onClick={onAgain}>
                    {t('again')}
                </Button>
            )}
        </div>
    );
}
