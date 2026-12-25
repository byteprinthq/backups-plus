import { Alert, Button, Card, Dialog, DropdownMenu, DropdownMenuItem, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, http, Input, PageHeading, PanelLink, ServerContentBlock, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { Ellipsis, GitCompareArrows, Lock, LockOpen, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { address, type Backup, isBusy, type Overview, refresh, useOverview } from './api';
import Compare from './Compare';
import Look from './Look';
import { Dot, Field, Problem, Stopped, type Tone, Wordless } from './parts';
import PlanDialog, { useSentence } from './Plan';
import Restore from './Restore';
import Runs from './Runs';
import { useWords, why } from './words';
import { useAddress } from './step';

type Open = { what: 'make' | 'plan' } | { what: 'look' | 'restore' | 'compare' | 'delete' | 'note'; id: number };

const SHOWN = 20;

export default function Page() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, ready, wordless, dir } = useWords();
    const { data, error, isFetching, refetch } = useOverview(uuid);
    const [dialog, setDialog] = useState<Open | null>(null);
    // A look into a backup is a step of the browser, a dialog is not.
    const [inside, look] = useAddress('inside', 'folder');
    const open: Open | null = inside ? { what: 'look', id: Number(inside) } : dialog;
    const setOpen = (next: Open) => (next.what === 'look' ? look(String(next.id)) : setDialog(next));
    const [shown, setShown] = useState(SHOWN);
    const close = () => (inside ? look('', true) : setDialog(null));
    const backup = open && 'id' in open ? data?.backups.find((one) => one.id === open.id) : undefined;
    const busy = data?.runs.some((run) => isBusy(run) && run.kind !== 'forget' && run.kind !== 'mark') ?? false;
    const make = data?.may.make && data.place && (
        <Button disabled={busy || data.trouble !== null || data.full !== null} onClick={() => setOpen({ what: 'make' })}>
            {t('make')}
        </Button>
    );

    if (open?.what === 'look' && backup && data) return <Look key={backup.id} backup={backup} overview={data} onClose={close} />;
    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='bakplus-page'>
                <PageHeading title={t('title')} description={<About link={data?.may.panel ?? false} />} actions={ready && data && data.backups.length > 0 ? make : undefined} />
                {wordless ? (
                    <Card>
                        <Wordless onAgain={wordless} />
                    </Card>
                ) : !ready || (!data && !error) ? (
                    <Spinner centered />
                ) : !data ? (
                    <Card>
                        <Problem text={why(error, t)} busy={isFetching} onAgain={() => void refetch()} />
                    </Card>
                ) : (
                    <div className='bakplus:grid bakplus:gap-5'>
                        {data.trouble && (
                            <Alert type='warning' className='bakplus-trouble'>
                                {data.trouble.message}
                            </Alert>
                        )}
                        {data.full && !data.trouble && (
                            <Alert type='warning' className='bakplus-full'>
                                {data.full}
                            </Alert>
                        )}
                        <State data={data} onPlan={() => setOpen({ what: 'plan' })} />
                        {data.found > 0 && <Found uuid={uuid} data={data} />}
                        <Runs uuid={uuid} runs={data.runs} may={data.may} />
                        {data.backups.length === 0 ? (
                            <Card>
                                <Empty className='bakplus-none'>
                                    <EmptyHeader>
                                        <EmptyTitle>{t('none')}</EmptyTitle>
                                        <EmptyDescription className='bakplus-quiet'>{t('none_text')}</EmptyDescription>
                                    </EmptyHeader>
                                    <EmptyContent>{make}</EmptyContent>
                                </Empty>
                            </Card>
                        ) : (
                            <Card title={t('list')} className='bakplus-list'>
                                <ul className='bakplus:divide-y bakplus:divide-border'>
                                    {data.backups.slice(0, shown).map((one) => (
                                        <Row key={one.id} uuid={uuid} backup={one} data={data} busy={busy} onOpen={(what) => setOpen({ what, id: one.id })} />
                                    ))}
                                </ul>
                                {data.backups.length > shown && (
                                    <div className='bakplus:pt-4 bakplus:text-center'>
                                        <Button isSecondary size='small' onClick={() => setShown(shown + 50)}>
                                            {t('more', { count: data.backups.length - shown })}
                                        </Button>
                                    </div>
                                )}
                            </Card>
                        )}
                    </div>
                )}
                {data && open?.what === 'make' && <Make uuid={uuid} data={data} onClose={close} />}
                {data && open?.what === 'plan' && <PlanDialog uuid={uuid} data={data} onClose={close} />}
                {data && backup && open?.what === 'restore' && <Restore backup={backup} data={data} paths={[]} second={false} onClose={close} />}
                {data && backup && open?.what === 'compare' && <Compare uuid={uuid} backup={backup} all={data.backups} onClose={close} />}
                {backup && open?.what === 'note' && <Note uuid={uuid} backup={backup} onClose={close} />}
                {backup && open?.what === 'delete' && <Delete uuid={uuid} backup={backup} last={data?.backups.length === 1} onClose={close} />}
            </div>
        </ServerContentBlock>
    );
}

/** The one thing people come for: is everything safe, and since when. */
function State({ data, onPlan }: { data: Overview; onPlan: () => void }) {
    const { t, ago, day, size, number } = useWords();
    const sentence = useSentence();
    const { care, place, limits } = data;
    const newest = data.backups.find((one) => !one.missing && !one.incomplete);
    const tone: Tone = care.failures > 0 || care.late ? 'bad' : care.good_at ? 'good' : 'none';
    const facts: [string, string][] = [];
    // Where the newest one lies, not where the next one would go.
    const [one, two] = newest ? [newest.place, newest.second?.there ? newest.second.name : null] : [place?.name, place?.second?.name];
    if (one) facts.push([t('fact.place'), two ? t('fact.places', { one, two }) : one]);
    if (newest) facts.push([t('fact.size'), t('fact.sizes', { size: size(newest.size), count: newest.files, files: number(newest.files) })]);
    facts.push([t('fact.space'), limits.space > 0 ? t('fact.of', { used: size(data.space), most: size(limits.space) }) : size(data.space)]);
    facts.push([t('fact.count'), limits.count > 0 ? t('fact.of', { used: number(data.count), most: number(limits.count) }) : number(data.count)]);

    return (
        <Card className='bakplus-state'>
            <div className='bakplus:grid bakplus:gap-5'>
                <div>
                    <p className='bakplus-last bakplus:flex bakplus:items-center bakplus:gap-2.5 bakplus:text-lg bakplus:font-semibold'>
                        <Dot tone={tone} />
                        {care.good_at ? t('last', { when: ago(care.good_at) }) : t('last_never')}
                    </p>
                    {care.failed !== null && (
                        <p role='alert' className='bakplus-failed bakplus:mt-1 bakplus:text-sm'>
                            {t('failed', { count: care.failures, reason: care.failed })}
                        </p>
                    )}
                    {care.failed === null && care.late && <p className='bakplus-late bakplus:mt-1 bakplus:text-sm'>{t('late')}</p>}
                </div>
                <dl className='bakplus-facts'>
                    {facts.map(([name, value]) => (
                        <div key={name}>
                            <dt>{name}</dt>
                            <dd>{value}</dd>
                        </div>
                    ))}
                </dl>
                <div className='bakplus-planned'>
                    <div className='bakplus:min-w-0'>
                        <p className='bakplus:text-sm bakplus:font-medium'>{sentence.plan(care.plan)}</p>
                        <p className='bakplus:text-sm bakplus-quiet'>
                            {care.next_at && `${t('next', { when: day(care.next_at) })} `}
                            {sentence.keep(care.keep)}
                        </p>
                        {care.rules_from && care.goes.length > 0 && (
                            <p className='bakplus-waits bakplus:mt-1 bakplus:flex bakplus:items-baseline bakplus:gap-2 bakplus:text-sm'>
                                <Dot tone='wait' />
                                <span>{t('keep.waits', { count: care.goes.length, when: day(care.rules_from) })}</span>
                            </p>
                        )}
                    </div>
                    {data.may.plan && (
                        <Button isSecondary size='small' onClick={onPlan}>
                            {t(care.next_at ? 'plan.change' : 'plan.make')}
                        </Button>
                    )}
                </div>
            </div>
        </Card>
    );
}

function Row({ uuid, backup, data, busy, onOpen }: { uuid: string; backup: Backup; data: Overview; busy: boolean; onOpen: (what: 'look' | 'restore' | 'compare' | 'delete' | 'note') => void }) {
    const { t, day, size } = useWords();
    const { may } = data;
    // Shows at once what was asked for; the panel says shortly after whether it is so.
    const [wish, setWish] = useState<boolean | null>(null);
    const locked = wish ?? backup.locked;
    const unreachable = (backup.away || backup.missing) && !backup.second?.there;
    const off = backup.leaving || unreachable || (data.trouble !== null && data.trouble.code !== 'no_place');
    const lock = async () => {
        setWish(!locked);
        try {
            await http.patch(`${address(uuid)}/${backup.id}`, { locked: !locked });
            await refresh(uuid);
        } catch (error) {
            toast.error(why(error, t));
        } finally {
            setWish(null);
        }
    };
    const hints = [
        ...(backup.lacks && backup.lacks.count > 0 ? [t(backup.lacks.count > Math.min(backup.lacks.files.length, 5) ? 'lacks_many' : 'lacks', { count: backup.lacks.count, names: backup.lacks.files.slice(0, 5).join(', ') })] : []),
        ...(backup.lacks?.databases ?? []).map((one) => t('lacks_database', { name: one.name, reason: one.why })),
        ...(backup.skipped.length > 0 ? [t('skipped', { count: backup.skipped.length, names: backup.skipped.slice(0, 5).join(', ') })] : []),
        ...(backup.found ? [t('found_one')] : []),
        ...(data.care.rules_from && data.care.goes.includes(backup.id) && !locked ? [t('goes', { when: day(data.care.rules_from) })] : []),
        ...backup.remarks,
        ...(backup.missing ? [t('missing', { place: backup.place ?? '?' })] : backup.away ? [t('away')] : []),
        ...(backup.second && !backup.second.there ? [t('second_failed', { place: backup.second.name ?? '?', reason: backup.second.message ?? '' })] : []),
    ];
    const canLock = locked ? may.delete : may.make;

    return (
        <li className='bakplus-row' data-leaving={backup.leaving || undefined}>
            <div className='bakplus:min-w-0 bakplus:grow'>
                <p className='bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:gap-x-2 bakplus:font-medium'>
                    <span className='bakplus-when bakplus:tabular-nums'>{day(backup.at, true)}</span>
                    {backup.incomplete && (
                        <span className='bakplus-incomplete bakplus:flex bakplus:items-center bakplus:gap-1.5 bakplus:text-sm'>
                            <Dot tone='bad' />
                            {t('incomplete')}
                        </span>
                    )}
                    {locked && (
                        <span className='bakplus-locked' title={t('locked')}>
                            <Lock aria-hidden size={14} />
                            <span className='bakplus:sr-only'>{t('locked')}</span>
                        </span>
                    )}
                </p>
                <p className='bakplus-about bakplus:text-sm bakplus-quiet'>
                    {backup.leaving ? t('leaving') : backup.note ? <bdi>{backup.note}</bdi> : backup.by ? t(`kind.${backup.kind}_by`, { name: backup.by }) : t(`kind.${backup.kind}`)}
                </p>
                {hints.map((hint) => (
                    <p key={hint} className='bakplus-hint bakplus:mt-1 bakplus:flex bakplus:items-baseline bakplus:gap-2 bakplus:text-sm'>
                        <Dot tone='wait' />
                        <span className='bakplus:min-w-0 bakplus:break-words'>{hint}</span>
                    </p>
                ))}
            </div>
            <p className='bakplus-size bakplus:text-sm bakplus:tabular-nums'>
                <span>{t('holds', { size: size(backup.size) })}</span>
                <span className='bakplus-quiet'>{t('new', { size: size(backup.added) })}</span>
            </p>
            <div className='bakplus-actions'>
                {may.files && (
                    <Button size='small' isSecondary disabled={off} onClick={() => onOpen('look')}>
                        {t('look')}
                    </Button>
                )}
                {may.restore && (
                    <Button size='small' isSecondary disabled={off || busy} onClick={() => onOpen('restore')}>
                        {t('restore')}
                    </Button>
                )}
                {(may.files || canLock || may.delete || may.make) && (
                    <DropdownMenu
                        triggerClassName='bakplus-more'
                        triggerContent={
                            <>
                                <Ellipsis aria-hidden size={18} />
                                <span className='bakplus:sr-only'>{t('actions', { date: day(backup.at) })}</span>
                            </>
                        }
                    >
                        {may.files && data.backups.length > 1 && (
                            <DropdownMenuItem icon={GitCompareArrows} disabled={off} onClick={() => onOpen('compare')}>
                                {t('compare.do')}
                            </DropdownMenuItem>
                        )}
                        {may.make && (
                            <DropdownMenuItem icon={Pencil} onClick={() => onOpen('note')}>
                                {t('note_change')}
                            </DropdownMenuItem>
                        )}
                        {canLock && (
                            <DropdownMenuItem icon={locked ? LockOpen : Lock} disabled={wish !== null || backup.leaving} onClick={() => void lock()}>
                                {t(locked ? 'unlock' : 'lock')}
                            </DropdownMenuItem>
                        )}
                        {may.delete && (
                            <DropdownMenuItem icon={Trash2} danger disabled={(locked && !backup.found) || backup.leaving} description={locked && !backup.found ? t('locked_text') : undefined} onClick={() => onOpen('delete')}>
                                {t('delete')}
                            </DropdownMenuItem>
                        )}
                    </DropdownMenu>
                )}
            </div>
        </li>
    );
}

function Make({ uuid, data, onClose }: { uuid: string; data: Overview; onClose: () => void }) {
    const { t, dir } = useWords();
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const go = async () => {
        setBusy(true);
        setStopped('');
        try {
            await http.post(address(uuid), { note });
            await refresh(uuid);
            onClose();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('make')} preventExternalClose={busy}>
            <form
                id='bakplus-form-page1'
                dir={dir}
                className='bakplus-make bakplus:grid bakplus:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void go();
                }}
            >
                <Field id='bakplus-note' label={t('note')} help={t('note_help')}>
                    <Input id='bakplus-note' value={note} maxLength={200} autoFocus aria-describedby='bakplus-note-help' onChange={(event) => setNote(event.target.value)} />
                </Field>
                <p className='bakplus:text-sm bakplus-quiet'>
                    {t(data.game ? 'make_game' : 'make_plain')} {data.databases > 0 && data.care.databases && t('make_databases', { count: data.databases })}
                </p>
                <Stopped text={stopped} />
            </form>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' form='bakplus-form-page1' isLoading={busy}>
                        {t('make')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}

function Note({ uuid, backup, onClose }: { uuid: string; backup: Backup; onClose: () => void }) {
    const { t, dir, day } = useWords();
    const [note, setNote] = useState(backup.note ?? '');
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const go = async () => {
        setBusy(true);
        setStopped('');
        try {
            await http.patch(`${address(uuid)}/${backup.id}`, { note: note.trim() || null });
            await refresh(uuid);
            onClose();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('note_of', { date: day(backup.at) })} preventExternalClose={busy}>
            <form
                id='bakplus-form-page2'
                dir={dir}
                className='bakplus:grid bakplus:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void go();
                }}
            >
                <Field id='bakplus-renote' label={t('note')}>
                    <Input id='bakplus-renote' value={note} maxLength={200} autoFocus onChange={(event) => setNote(event.target.value)} />
                </Field>
                <Stopped text={stopped} />
            </form>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' form='bakplus-form-page2' isLoading={busy}>
                        {t('save')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}

function Delete({ uuid, backup, last, onClose }: { uuid: string; backup: Backup; last: boolean; onClose: () => void }) {
    const { t, day } = useWords();
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const go = async () => {
        setBusy(true);
        setStopped('');
        try {
            await http.post(`${address(uuid)}/delete`, { ids: [backup.id] });
            await refresh(uuid);
            onClose();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };
    return (
        <Dialog.Confirm open title={t('delete_ask', { date: day(backup.at) })} confirm={t('delete')} pending={busy} onClose={onClose} onConfirmed={() => void go()}>
            <span className='bakplus-ask'>{t(last ? 'delete_last' : 'delete_text')}</span> <Stopped text={stopped} />
        </Dialog.Confirm>
    );
}

/** The panel has backups of its own. People should know which is which. */
function About({ link }: { link: boolean }) {
    const { t } = useWords();
    const { identifier, feature_limits } = useCurrentServerRequired().attributes;
    return (
        <span className='bakplus-quiet'>
            {t('about')}{' '}
            {link && (feature_limits.backups ?? 0) > 0 && (
                <PanelLink className='bakplus-link bakplus-inline' destination={{ to: '/server/$id/backups', params: { id: identifier } }}>
                    {t('about_link')}
                </PanelLink>
            )}
        </span>
    );
}

/** Backups that were found again at a storage. Nobody knows which of them were locked before, so all are until a person decides. */
function Found({ uuid, data }: { uuid: string; data: Overview }) {
    const { t } = useWords();
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const go = async () => {
        setBusy(true);
        setStopped('');
        try {
            await http.post(`${address(uuid)}/release`);
            await refresh(uuid);
            setAsking(false);
        } catch (error) {
            setStopped(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Card className='bakplus-again'>
            <div className='bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:justify-between bakplus:gap-3 bakplus:text-sm'>
                <p className='bakplus:min-w-0 bakplus:grow bakplus:basis-60'>{t('found', { count: data.found })}</p>
                {data.may.delete && (
                    <Button size='small' isSecondary onClick={() => setAsking(true)}>
                        {t('found_release')}
                    </Button>
                )}
            </div>
            {asking && (
                <Dialog.Confirm open title={t('found_ask', { count: data.found })} confirm={t('found_release')} pending={busy} onClose={() => setAsking(false)} onConfirmed={() => void go()}>
                    <span className='bakplus-ask'>{t('found_ask_text')}</span> <Stopped text={stopped} />
                </Dialog.Confirm>
            )}
        </Card>
    );
}
