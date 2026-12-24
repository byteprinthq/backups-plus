import { Button, Dialog, http, Input, Select, Switch, TextArea, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useEffect, useMemo, useState } from 'react';
import { address, type Going, type Keep, type Overview, type Plan, type Preview, refresh } from './api';
import { Count, Dot, Field, isCount, Stopped, toFirstWrong } from './parts';
import { useWords, why } from './words';

type Span = 'days' | 'weeks' | 'months';
const most: Record<Span, number> = { days: 366, weeks: 520, months: 240 };
const spans = Object.keys(most) as Span[];
const own = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
const zones = (): string[] => {
    const all = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];
    return [...new Set([own, 'UTC', ...all])];
};
/** Monday is 1. The first of January 2024 was one. */
const weekday = (day: number, locale: string, width: 'long' | 'short') => new Intl.DateTimeFormat(locale, { weekday: width, timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, day)));

/** Plan and rules as people would say them. */
export function useSentence() {
    const { t, locale } = useWords();
    const list = (all: string[]) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(all);
    const time = (plan: Plan) => {
        const [hour = 4, minute = 0] = (plan.at ?? '04:00').split(':').map(Number);
        const text = new Intl.DateTimeFormat(locale, { timeStyle: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, 1, hour, minute)));
        return plan.zone === own ? text : `${text} (${plan.zone})`;
    };
    return {
        plan: (plan: Plan | null): string => {
            if (!plan || plan.kind === 'off') return t('says.off');
            if (plan.kind === 'hours') return t('says.hours', { count: plan.every ?? 1 });
            if (plan.kind === 'daily') return t('says.daily', { time: time(plan) });
            return t('says.weekly', { days: list([...(plan.days ?? [])].sort((a, b) => a - b).map((day) => weekday(day, locale, 'long'))), time: time(plan) });
        },
        keep: (keep: Keep): string => {
            const parts = [keep.days && t('says.days', { count: keep.days }), keep.weeks && t('says.weeks', { count: keep.weeks }), keep.months && t('says.months', { count: keep.months })].filter((one): one is string => typeof one === 'string');
            return parts.length === 0 ? t('says.all') : t('says.keep', { what: list(parts) });
        },
    };
}

export default function PlanDialog({ uuid, data, onClose }: { uuid: string; data: Overview; onClose: () => void }) {
    const { t, dir, day, locale } = useWords();
    const least = data.limits.hours;
    const [plan, setPlan] = useState<Required<Plan>>({ kind: 'daily', every: Math.max(6, least), at: '04:00', days: [1], zone: own, ...data.care.plan, ...(data.care.plan ? {} : { kind: 'daily' }) });
    const [counts, setCounts] = useState<Record<Span, string>>({ days: String(data.care.keep.days), weeks: String(data.care.keep.weeks), months: String(data.care.keep.months) });
    const [hand, setHand] = useState(data.care.keep.hand);
    const good = spans.every((span) => isCount(counts[span], most[span]));
    const { days, weeks, months } = counts;
    const keep = useMemo<Keep>(() => ({ days: Number(days), weeks: Number(weeks), months: Number(months), hand }), [days, weeks, months, hand]);
    const [ignored, setIgnored] = useState(data.care.ignored ?? '');
    const [databases, setDatabases] = useState(data.care.databases);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [wrong, setWrong] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    /** What the new rules let go. Shown, and sent along only when the person said yes to exactly these. */
    const [asked, setAsked] = useState<{ from: string; goes: Going[] } | null>(null);
    const ask = useDebouncedCallback(async (plan: Plan, keep: Keep) => {
        try {
            setPreview((await http.post<Preview>(`${address(uuid)}/preview`, { plan, keep })).data);
            setWrong(null);
        } catch (error) {
            setWrong(why(error, t));
        }
    }, 300);
    useEffect(() => {
        if (good) void ask(plan, keep);
        else setPreview(null);
    }, [plan, keep, good]);
    const save = async (goes?: number[]) => {
        if (!good) return toFirstWrong();
        setBusy(true);
        setWrong(null);
        try {
            await http.put(`${address(uuid)}/plan`, { plan, keep, ignored, databases, goes });
            await refresh(uuid);
            toast.success(t('plan.saved'));
            onClose();
        } catch (error) {
            const answer = (error as { response?: { data?: { code?: string; from: string; goes: Going[] } } }).response?.data;
            if (answer?.code === 'rules_ask') setAsked(answer);
            else setWrong(why(error, t));
            setBusy(false);
        }
    };
    const change = (some: Partial<Plan>) => setPlan({ ...plan, ...some });
    const hours = [1, 2, 3, 4, 6, 8, 12, 24, 48].filter((one) => one >= least || one === plan.every);
    if (!hours.includes(plan.every)) hours.push(plan.every);
    const stay = preview?.backups.filter((one) => one.why) ?? [];
    const go = preview?.backups.filter((one) => one.gone) ?? [];

    if (asked) {
        return (
            <Dialog open onClose={() => setAsked(null)} title={t('keep.ask', { count: asked.goes.length, when: day(asked.from, true) })} preventExternalClose={busy}>
                <div dir={dir} className='bakplus-plan bakplus:grid bakplus:gap-4'>
                    <p className='bakplus:text-sm'>{t('keep.ask_text')}</p>
                    <ul className='bakplus-going'>
                        {asked.goes.map((one) => (
                            <li key={one.id}>
                                <span className='bakplus:tabular-nums'>{day(one.at, true)}</span> {one.note && <bdi className='bakplus-quiet'>{one.note}</bdi>}
                            </li>
                        ))}
                    </ul>
                    <Stopped text={wrong ?? ''} />
                </div>
                <Dialog.Footer>
                    <div dir={dir} className='bakplus-foot'>
                        <Button isSecondary disabled={busy} onClick={() => setAsked(null)}>
                            {t('keep.ask_no')}
                        </Button>
                        <Button color='red' isLoading={busy} onClick={() => void save(asked.goes.map((one) => one.id))}>
                            {t('keep.ask_yes')}
                        </Button>
                    </div>
                </Dialog.Footer>
            </Dialog>
        );
    }
    return (
        <Dialog open onClose={onClose} title={t('plan.title')} preventExternalClose={busy}>
            <form
                noValidate
                id='bakplus-form-plan1'
                dir={dir}
                className='bakplus-plan bakplus:grid bakplus:gap-6'
                onSubmit={(event) => {
                    event.preventDefault();
                    void save();
                }}
            >
                <section className='bakplus:grid bakplus:gap-4'>
                    <Field id='bakplus-kind' label={t('plan.when')}>
                        <Select id='bakplus-kind' value={plan.kind} options={(['off', 'hours', 'daily', 'weekly'] as const).map((kind) => ({ value: kind, label: t(`plan.${kind}`), disabled: (kind === 'daily' && least > 24) || (kind === 'weekly' && least > 24) }))} onChange={(kind) => change({ kind: kind as Plan['kind'] })} />
                    </Field>
                    {plan.kind === 'hours' && (
                        <Field id='bakplus-every' label={t('plan.every')}>
                            <Select id='bakplus-every' value={plan.every} options={hours.sort((a, b) => a - b).map((count) => ({ value: count, label: t('plan.hours_count', { count }) }))} onChange={(every) => change({ every: Number(every) })} />
                        </Field>
                    )}
                    {plan.kind === 'weekly' && (
                        <fieldset className='bakplus-days'>
                            <legend className='bakplus:mb-1.5 bakplus:text-sm bakplus:font-medium'>{t('plan.days')}</legend>
                            <div>
                                {[1, 2, 3, 4, 5, 6, 7].map((one) => (
                                    <button key={one} type='button' aria-pressed={plan.days.includes(one)} aria-label={weekday(one, locale, 'long')} onClick={() => change({ days: plan.days.includes(one) ? (plan.days.length > 1 ? plan.days.filter((day) => day !== one) : plan.days) : [...plan.days, one] })}>
                                        {weekday(one, locale, 'short')}
                                    </button>
                                ))}
                            </div>
                        </fieldset>
                    )}
                    {(plan.kind === 'daily' || plan.kind === 'weekly') && (
                        <div className='bakplus:grid bakplus:gap-4 bakplus:sm:grid-cols-2'>
                            <Field id='bakplus-at' label={t('plan.at')}>
                                <Input id='bakplus-at' type='time' required value={plan.at} onChange={(event) => event.target.value && change({ at: event.target.value.slice(0, 5) })} />
                            </Field>
                            <Field id='bakplus-zone' label={t('plan.zone')}>
                                <Select id='bakplus-zone' value={plan.zone} options={zones().map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }))} onChange={(zone) => change({ zone: String(zone) })} />
                            </Field>
                        </div>
                    )}
                    {preview && preview.next.length > 0 && <p className='bakplus:text-sm bakplus-quiet'>{t('plan.next', { dates: preview.next.map((one) => day(one)).join('; ') })}</p>}
                </section>
                <section className='bakplus:grid bakplus:gap-4'>
                    <div>
                        <h3 className='bakplus:text-base bakplus:font-semibold'>{t('keep.title')}</h3>
                        <p className='bakplus:text-sm bakplus-quiet'>{t('keep.text')}</p>
                    </div>
                    <div className='bakplus-counts'>
                        {spans.map((span) => (
                            <Field key={span} id={`bakplus-${span}`} label={t(`keep.${span}`)} wrong={!isCount(counts[span], most[span]) && t('keep.number', { most: most[span] })}>
                                <Count id={`bakplus-${span}`} value={counts[span]} wrong={!isCount(counts[span], most[span])} onChange={(value) => setCounts({ ...counts, [span]: value })} />
                            </Field>
                        ))}
                    </div>
                    <Switch checked={hand} onChange={setHand} label={t('keep.hand')} />
                    {preview && preview.backups.length > 0 && (
                        <details className='bakplus-preview' open={go.length > 0 || undefined}>
                            <summary>{go.length === 0 ? t('keep.all_stay', { count: stay.length }) : t('keep.some_go', { count: go.length, when: day(preview.from) })}</summary>
                            <ul>
                                {preview.backups.map((one) => (
                                    <li key={one.id} data-goes={one.gone !== null || undefined}>
                                        <Dot tone={one.gone ? 'bad' : 'good'} />
                                        <span className='bakplus:min-w-0 bakplus:grow'>
                                            <span className='bakplus:tabular-nums'>{day(one.at, true)}</span> {one.note && <bdi className='bakplus-quiet'>{one.note}</bdi>}
                                        </span>
                                        <span className='bakplus:text-end bakplus-quiet'>{one.gone ? t(`keep.go_${one.gone}`) : (one.why ?? []).map((why) => t(`keep.why_${why}`)).join(', ')}</span>
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                </section>
                <section className='bakplus:grid bakplus:gap-4'>
                    {data.databases > 0 && <Switch checked={databases} onChange={setDatabases} label={t('plan.databases', { count: data.databases })} description={t('plan.databases_text')} />}
                    <Field id='bakplus-ignored' label={t('plan.ignored')} help={t('plan.ignored_text')}>
                        <TextArea id='bakplus-ignored' dir='ltr' rows={3} value={ignored} placeholder={'/logs/\n*.tmp'} spellCheck={false} aria-describedby='bakplus-ignored-help' onChange={(event) => setIgnored(event.target.value)} />
                    </Field>
                </section>
                <Stopped text={wrong ?? ''} />
            </form>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' form='bakplus-form-plan1' isLoading={busy}>
                        {t('save')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
