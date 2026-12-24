import { Button, Card, Dialog, http, Input, PanelLink, Spinner, Switch, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Count, Dot, isCount, Problem, Stopped, type Tone } from '../parts';
import { useWords, why } from '../words';
import { base, type Limits, refresh, type Server, type Servers as All, type Setup, type Show, useServers } from './api';

const shows: Show[] = ['all', 'trouble', 'none', 'gone'];

/** Every server and how it stands, those in need first. */
export default function Servers({ setup }: { setup: Setup }) {
    const { t } = useWords();
    const [show, setShow] = useState<Show>('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [limits, setLimits] = useState<Server | null>(null);
    const [deleting, setDeleting] = useState<Server | null>(null);
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const { data, error, isFetching, refetch } = useServers(show, search, page);
    const look = useDebouncedCallback((text: string) => {
        setSearch(text.trim());
        setPage(1);
    }, 250);
    const { sums } = setup;
    const counts: Partial<Record<Show, number>> = { all: sums.servers, trouble: sums.late, none: sums.none, gone: sums.gone };
    const forget = async (server: Server) => {
        setBusy(true);
        setStopped('');
        try {
            await http.delete(`${base}/gone/${server.uuid}`);
            await refresh();
            setDeleting(null);
        } catch (error) {
            setStopped(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <div className='bakplus-servers bakplus:grid bakplus:gap-4'>
            <p className='bakplus-verdict bakplus:flex bakplus:items-center bakplus:gap-2.5 bakplus:text-lg bakplus:font-semibold'>
                <Dot tone={sums.late > 0 ? 'bad' : sums.none > 0 ? 'none' : 'good'} />
                {sums.late > 0 ? t('admin.late', { count: sums.late, days: setup.late_days }) : sums.none > 0 ? t('admin.none_yet', { count: sums.none }) : t('admin.all_well')}
            </p>
            {sums.running + sums.waiting > 0 && <p className='bakplus:text-sm bakplus-quiet'>{t('admin.busy', { running: sums.running, waiting: sums.waiting })}</p>}
            <div className='bakplus-tools'>
                <div role='group' aria-label={t('admin.show')} className='bakplus-kinds'>
                    {shows.map((one) => (
                        <button
                            key={one}
                            type='button'
                            aria-pressed={show === one}
                            onClick={() => {
                                setShow(one);
                                setPage(1);
                            }}
                        >
                            {t(`admin.show_${one}`)}
                            {counts[one] !== undefined && <span className='bakplus-quiet bakplus:tabular-nums'>{counts[one]}</span>}
                        </button>
                    ))}
                </div>
                <Input aria-label={t('admin.search')} placeholder={t('admin.search')} defaultValue={search} onChange={(event) => look(event.target.value)} />
            </div>
            <Card>
                {!data && !error ? (
                    <Spinner centered />
                ) : !data ? (
                    <Problem text={why(error, t)} busy={isFetching} onAgain={() => void refetch()} />
                ) : data.servers.length === 0 ? (
                    <p className='bakplus:py-8 bakplus:text-center bakplus:text-sm bakplus-quiet'>{t(show === 'trouble' && !search ? 'admin.no_trouble' : 'admin.no_servers')}</p>
                ) : (
                    <ul className='bakplus:divide-y bakplus:divide-border'>
                        {data.servers.map((server) => (
                            <Row key={server.uuid} server={server} days={setup.gone_days} onLimits={() => setLimits(server)} onDelete={() => setDeleting(server)} />
                        ))}
                    </ul>
                )}
            </Card>
            {data && data.pages > 1 && (
                <div className='bakplus:flex bakplus:items-center bakplus:justify-center bakplus:gap-3 bakplus:text-sm'>
                    <Button size='small' isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>
                        {t('admin.before')}
                    </Button>
                    <span className='bakplus:tabular-nums'>{t('admin.page', { page, pages: data.pages })}</span>
                    <Button size='small' isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                        {t('admin.after')}
                    </Button>
                </div>
            )}
            {limits && data && <LimitsDialog server={limits} first={data.first} onClose={() => setLimits(null)} />}
            {deleting && (
                <Dialog.Confirm open title={t('admin.gone_ask', { name: deleting.name })} confirm={t('delete')} pending={busy} onClose={() => (setDeleting(null), setStopped(''))} onConfirmed={() => void forget(deleting)}>
                    <span className='bakplus-ask'>{t('admin.gone_text', { count: deleting.count })}</span> {deleting.locked > 0 && t('admin.gone_locked', { count: deleting.locked })} <Stopped text={stopped} />
                </Dialog.Confirm>
            )}
        </div>
    );
}

function Row({ server, days, onLimits, onDelete }: { server: Server; days: number; onLimits: () => void; onDelete: () => void }) {
    const { t, ago, size, day } = useWords();
    const [busy, setBusy] = useState(false);
    const tone: Tone = server.late || server.failures > 0 ? 'bad' : server.good_at ? 'good' : 'none';
    const make = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/servers/${server.uuid}/backup`);
            toast.success(t('admin.queued', { name: server.name }));
            await refresh();
        } catch (error) {
            toast.error(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    const until = server.gone_at && days > 0 ? new Date(new Date(server.gone_at).getTime() + days * 86_400_000).toISOString() : null;
    return (
        <li className='bakplus-server'>
            <div className='bakplus:min-w-0 bakplus:grow'>
                <p className='bakplus:flex bakplus:items-center bakplus:gap-2 bakplus:font-medium'>
                    <Dot tone={server.gone_at ? 'none' : tone} />
                    {server.id ? (
                        <PanelLink className='bakplus-link bakplus:truncate' destination={{ extension: 'backups-plus', screen: 'main', params: { id: server.id } }}>
                            {server.name}
                        </PanelLink>
                    ) : (
                        <bdi className='bakplus:truncate'>{server.name}</bdi>
                    )}
                </p>
                <p className='bakplus:ps-4 bakplus:text-sm bakplus-quiet'>
                    {server.gone_at
                        ? server.locked === server.count || !until
                            ? t('admin.gone_kept', { date: day(server.gone_at) })
                            : t('admin.gone_until', { date: day(server.gone_at), until: day(until) })
                        : [server.owner, server.node, server.place ?? t('admin.no_place')].filter(Boolean).join(', ')}
                </p>
                {(server.failed || server.late) && <p className='bakplus:ps-4 bakplus:text-sm'>{server.failed ?? t('admin.is_late')}</p>}
            </div>
            <p className='bakplus-server-last bakplus:text-sm'>
                <span>{server.good_at ? ago(server.good_at) : t(server.gone_at ? 'admin.deleted' : 'last_never')}</span>
                <span className='bakplus-quiet'>{t('admin.has', { count: server.count, size: size(server.space) })}</span>
            </p>
            <div className='bakplus-actions'>
                {server.gone_at ? (
                    <Button size='small' isSecondary onClick={onDelete}>
                        {t('delete')}
                    </Button>
                ) : (
                    <>
                        <Button size='small' isSecondary onClick={onLimits}>
                            {t('admin.limits')}
                        </Button>
                        <Button size='small' isSecondary isLoading={busy} disabled={!server.place || server.suspended} onClick={() => void make()}>
                            {t('make')}
                        </Button>
                    </>
                )}
            </div>
        </li>
    );
}

const kinds = ['count', 'space', 'hours'] as const;
const most = { count: 10_000, space: 100_000_000, hours: 168 };

const text = (value: number | null | undefined) => (value === null || value === undefined ? null : String(value));

function LimitsDialog({ server, first, onClose }: { server: Server; first: All['first']; onClose: () => void }) {
    const { t, dir } = useWords();
    const [limits, setLimits] = useState<Record<(typeof kinds)[number], string | null>>(() => ({ count: text(server.limits.count), space: text(server.limits.space), hours: text(server.limits.hours) }));
    const bad = (kind: (typeof kinds)[number]) => limits[kind] !== null && !(isCount(limits[kind], most[kind]) && (kind !== 'hours' || Number(limits[kind]) > 0));
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const save = async () => {
        if (kinds.some(bad)) return;
        setBusy(true);
        setStopped('');
        const wish = Object.fromEntries(kinds.map((kind) => [kind, limits[kind] === null ? null : Number(limits[kind])])) as Limits;
        try {
            await http.patch(`${base}/servers/${server.uuid}`, wish);
            await refresh();
            onClose();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('admin.limits_of', { name: server.name })} preventExternalClose={busy}>
            <form
                id='bakplus-form-servers1'
                dir={dir}
                className='bakplus-limits bakplus:grid bakplus:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void save();
                }}
            >
                {kinds.map((kind) => (
                    <div key={kind} className='bakplus:grid bakplus:gap-2'>
                        <Switch checked={limits[kind] !== null} onChange={(on) => setLimits({ ...limits, [kind]: on ? String(first[kind]) : null })} label={t(`admin.limit_${kind}`)} description={limits[kind] === null ? t('admin.limit_all', { value: first[kind] || t('admin.limit_none') }) : t(`admin.limit_${kind}_help`)} />
                        {limits[kind] !== null && <Count id={`bakplus-limit-${kind}`} label={t(`admin.limit_${kind}`)} value={limits[kind]} wrong={bad(kind)} onChange={(value) => setLimits({ ...limits, [kind]: value })} />}
                        {bad(kind) && (
                            <p id={`bakplus-limit-${kind}-wrong`} role='alert' className='bakplus-stopped bakplus:text-sm'>
                                {t(kind === 'hours' ? 'admin.need_hours' : 'admin.need_number', { most: most[kind] })}
                            </p>
                        )}
                    </div>
                ))}
                <Stopped text={stopped} />
            </form>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' form='bakplus-form-servers1' isLoading={busy}>
                        {t('save')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
