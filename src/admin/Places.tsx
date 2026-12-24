import { Button, Card, Dialog, DropdownMenu, DropdownMenuItem, http, Select, Spinner, toast } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { useState } from 'react';
import { Dot, Problem, Stopped } from '../parts';
import { useWords, why } from '../words';
import { base, type Found, type Place, refresh, type Setup, type Tested, tried } from './api';
import PlaceDialog from './PlaceDialog';

type Open = { what: 'add' } | { what: 'change' | 'remove' | 'found'; place: Place };

export default function Places({ setup }: { setup: Setup }) {
    const { t } = useWords();
    const [open, setOpen] = useState<Open | null>(null);
    const [removing, setRemoving] = useState(false);
    const [stopped, setStopped] = useState('');
    const close = () => {
        setOpen(null);
        setStopped('');
    };
    const remove = async (place: Place) => {
        setRemoving(true);
        setStopped('');
        try {
            await http.delete(`${base}/places/${place.id}`);
            await refresh();
            close();
        } catch (error) {
            setStopped(why(error, t));
        } finally {
            setRemoving(false);
        }
    };
    const move = async (at: number, by: number) => {
        const ids = setup.places.map((place) => place.id);
        const [id] = ids.splice(at, 1);
        if (id === undefined) return;
        ids.splice(at + by, 0, id);
        try {
            await http.put(`${base}/order`, { ids });
            await refresh();
        } catch (error) {
            toast.error(why(error, t));
        }
    };
    return (
        <div className='bakplus-places bakplus:grid bakplus:gap-4'>
            <div className='bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:justify-between bakplus:gap-3'>
                <p className='bakplus:min-w-0 bakplus:grow bakplus:basis-72 bakplus:text-sm bakplus-quiet'>{t('admin.places_text')}</p>
                <Button onClick={() => setOpen({ what: 'add' })}>{t('admin.add')}</Button>
            </div>
            {setup.places.map((place, at) => (
                <Row key={place.id} place={place} setup={setup} onOpen={(what) => setOpen({ what, place })} onUp={at > 0 ? () => void move(at, -1) : undefined} onDown={at < setup.places.length - 1 ? () => void move(at, 1) : undefined} />
            ))}
            {open?.what === 'add' && <PlaceDialog setup={setup} onClose={close} />}
            {open?.what === 'change' && <PlaceDialog setup={setup} place={open.place} onClose={close} />}
            {open?.what === 'found' && <Search place={open.place} onClose={close} />}
            {open?.what === 'remove' && (
                <Dialog.Confirm open title={t('admin.remove_ask', { name: open.place.name })} confirm={t('admin.remove')} pending={removing} onClose={close} onConfirmed={() => void remove(open.place)}>
                    <span className='bakplus-ask'>{t('admin.remove_text')}</span> {!open.place.key_kept && t('admin.remove_key')} <Stopped text={stopped} />
                </Dialog.Confirm>
            )}
        </div>
    );
}

function Row({ place, setup, onOpen, onUp, onDown }: { place: Place; setup: Setup; onOpen: (what: 'change' | 'remove' | 'found') => void; onUp?: () => void; onDown?: () => void }) {
    const { t, ago, size, number } = useWords();
    const [busy, setBusy] = useState(false);
    const [tested, setTested] = useState<Tested[] | null>(null);
    const run = async (work: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await work();
        } catch (error) {
            toast.error(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    const test = () => run(async () => setTested((await tried<{ nodes: Tested[] }>('post', `/places/${place.id}/test`, {})).nodes));
    const check = () =>
        run(async () => {
            await http.post(`${base}/places/${place.id}/check`);
            await refresh();
        });
    const names = (ids: number[], all: { id: number; name: string }[]) => all.filter((one) => ids.includes(one.id)).map((one) => one.name).join(', ');
    const second = setup.places.find((one) => one.id === place.second_id);
    const where = place.kind === 'local' ? t('admin.on_node', { folder: String(place.config.folder) }) : place.kind === 's3' ? String(place.config.address) : `${String(place.config.user)}@${String(place.config.host)}:${String(place.config.folder)}`;
    const problem = place.check ?? place.try;
    const lines = [
        ...(place.backups > 0 || place.copies === 0 ? [t('admin.has', { count: place.backups, size: size(place.added) })] : []),
        ...(place.copies > 0 ? [t('admin.holds', { count: place.copies })] : []),
        ...(place.nodes.length > 0 ? [t('admin.only_nodes', { names: names(place.nodes, setup.nodes) })] : []),
        ...(place.eggs.length > 0 ? [t('admin.only_eggs', { names: names(place.eggs, setup.eggs) })] : []),
        ...(second ? [t('admin.copies_to', { name: second.name })] : []),
    ];
    return (
        <Card className='bakplus-place'>
            <div className='bakplus:grid bakplus:gap-3'>
                <div className='bakplus:flex bakplus:items-start bakplus:gap-3'>
                    <div className='bakplus:min-w-0 bakplus:grow'>
                        <h3 className='bakplus:font-semibold'>{place.name}</h3>
                        <p className='bakplus:text-sm bakplus:break-all bakplus-quiet'>
                            <bdi>{where}</bdi>
                        </p>
                    </div>
                    <DropdownMenu
                        triggerClassName='bakplus-more'
                        triggerContent={
                            <>
                                <Ellipsis aria-hidden size={18} />
                                <span className='bakplus:sr-only'>{t('actions', { date: place.name })}</span>
                            </>
                        }
                    >
                        <DropdownMenuItem onClick={() => onOpen('change')}>{t('admin.change')}</DropdownMenuItem>
                        <DropdownMenuItem onClick={() => onOpen('found')}>{t('admin.find')}</DropdownMenuItem>
                        {onUp && <DropdownMenuItem onClick={onUp}>{t('admin.up')}</DropdownMenuItem>}
                        {onDown && <DropdownMenuItem onClick={onDown}>{t('admin.down')}</DropdownMenuItem>}
                        <DropdownMenuItem danger onClick={() => onOpen('remove')}>
                            {t('admin.remove')}
                        </DropdownMenuItem>
                    </DropdownMenu>
                </div>
                <ul className='bakplus:grid bakplus:gap-0.5 bakplus:text-sm'>
                    {lines.map((line) => (
                        <li key={line}>{line}</li>
                    ))}
                </ul>
                {place.parts.length > 1 && place.parts.some((part) => part.check ?? part.try) && (
                    <ul className='bakplus:grid bakplus:gap-1 bakplus:text-sm'>
                        {place.parts
                            .filter((part) => part.check ?? part.try)
                            .map((part) => (
                                <li key={part.number} className='bakplus:flex bakplus:items-baseline bakplus:gap-2'>
                                    <Dot tone='bad' />
                                    <span className='bakplus:min-w-0'>{`${part.node ?? t('admin.node_gone')}: ${part.check ?? part.try ?? ''}`}</span>
                                </li>
                            ))}
                    </ul>
                )}
                <div className='bakplus:flex bakplus:flex-wrap bakplus:items-center bakplus:justify-between bakplus:gap-3'>
                    <p className='bakplus:flex bakplus:min-w-0 bakplus:items-baseline bakplus:gap-2 bakplus:text-sm' role='status'>
                        <Dot tone={!place.active ? 'none' : problem ? 'bad' : place.checked_at ? 'good' : 'none'} />
                        <span className='bakplus:min-w-0'>
                            {!place.active ? t('admin.paused') : place.checking ? t('admin.checking') : place.check ? t('admin.check_bad', { reason: place.check }) : place.try ? t('admin.try_bad', { reason: place.try }) : place.checked_at ? t(place.tried_at ? 'admin.check_good_tried' : 'admin.check_good', { when: ago(place.checked_at) }) : t('admin.check_never')}
                        </span>
                    </p>
                    <div className='bakplus:flex bakplus:gap-2'>
                        <Button size='small' isSecondary isLoading={busy} onClick={() => void test()}>
                            {t('admin.test')}
                        </Button>
                        <Button size='small' isSecondary disabled={busy || place.checking || place.backups + place.copies === 0} onClick={() => void check()}>
                            {t('admin.check')}
                        </Button>
                    </div>
                </div>
                {tested && (
                    <ul className='bakplus-tested bakplus:grid bakplus:gap-1 bakplus:text-sm' role='status'>
                        {tested.length === 0 && <li>{t('admin.no_nodes')}</li>}
                        {tested.map((one) => (
                            <li key={one.node} className='bakplus:flex bakplus:items-baseline bakplus:gap-2'>
                                <Dot tone={one.ok ? 'good' : 'bad'} />
                                <span>{one.ok ? t('admin.reached', { node: one.node }) : `${one.node}: ${one.message ?? ''}`}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Card>
    );
}

/** Everybody who has backups there, also from a panel that is no more, and a way to give them to a server of today. */
function Search({ place, onClose }: { place: Place; onClose: () => void }) {
    const { t, dir, day, number } = useWords();
    const { data, error, isFetching, refetch } = useQuery({
        queryKey: ['backups-plus', 'admin', 'found', place.id],
        queryFn: () => tried<{ found: Found[]; troubles: { node: string; message: string }[] }>('post', `/places/${place.id}/found`, {}),
        staleTime: 0,
        retry: false,
    });
    const { data: servers } = useQuery({ queryKey: ['backups-plus', 'admin', 'names'], queryFn: async () => (await http.get<{ data: { attributes: { uuid: string; name: string } }[] }>('/api/client', { params: { type: 'admin-all', per_page: 100 } })).data.data.map((one) => one.attributes) });
    const [to, setTo] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<string | null>(null);
    const [stopped, setStopped] = useState('');
    const hand = async (one: Found) => {
        const id = `${one.host} ${one.part}`;
        setBusy(id);
        setStopped('');
        try {
            const { data } = await http.post<{ count: number }>(`${base}/places/${place.id}/hand`, { host: one.host, part: one.part, server: one.server ? one.owner : to[id] }, { timeout: 65_000 });
            toast.success(t('admin.handed', { count: data.count }));
            await refetch();
            void refresh();
        } catch (error) {
            setStopped(why(error, t));
        } finally {
            setBusy(null);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('admin.found_title', { name: place.name })}>
            <div dir={dir} className='bakplus-found bakplus:grid bakplus:gap-4'>
                <p className='bakplus:text-sm bakplus-quiet'>{t('admin.found_text')}</p>
                {!data && isFetching ? (
                    <Spinner centered />
                ) : !data ? (
                    <Problem text={why(error, t)} busy={isFetching} onAgain={() => void refetch()} />
                ) : (
                    <>
                        {data.troubles.map((one) => (
                            <Problem key={one.node} text={`${one.node}: ${one.message}`} />
                        ))}
                        {data.found.length === 0 && <p className='bakplus:py-6 bakplus:text-center bakplus:text-sm'>{t('admin.found_none')}</p>}
                        <ul className='bakplus:divide-y bakplus:divide-border'>
                            {data.found.map((one) => {
                                const id = `${one.host} ${one.part}`;
                                return (
                                    <li key={id} className='bakplus:grid bakplus:gap-2 bakplus:py-3'>
                                        <p className='bakplus:font-medium'>
                                            <bdi>{one.name ?? one.host}</bdi>
                                        </p>
                                        <p className='bakplus:text-sm bakplus-quiet'>{t('admin.found_row', { count: one.count, backups: number(one.count), date: day(one.at), node: one.node_name })}</p>
                                        {one.server ? (
                                            <div className='bakplus:flex bakplus:items-center bakplus:gap-2'>
                                                <p className='bakplus:min-w-0 bakplus:grow bakplus:text-sm'>{t('admin.belongs', { name: one.server })}</p>
                                                {one.known < one.count && (
                                                    <Button size='small' isSecondary isLoading={busy === id} onClick={() => void hand(one)}>
                                                        {t('admin.into_list')}
                                                    </Button>
                                                )}
                                            </div>
                                        ) : (
                                            <div className='bakplus:flex bakplus:items-center bakplus:gap-2'>
                                                <div className='bakplus:min-w-0 bakplus:grow'>
                                                    <Select id={`bakplus-to-${id.replace(' ', '-')}`} value={to[id]} placeholder={t('admin.choose_server')} options={(servers ?? []).map((server) => ({ value: server.uuid, label: server.name }))} onChange={(value) => setTo({ ...to, [id]: String(value) })} />
                                                </div>
                                                <Button size='small' disabled={!to[id]} isLoading={busy === id} onClick={() => void hand(one)}>
                                                    {t('admin.hand')}
                                                </Button>
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </>
                )}
                <Stopped text={stopped} />
            </div>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary onClick={onClose}>
                        {t('close')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
