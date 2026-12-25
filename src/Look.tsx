import { Button, Card, Checkbox, http, Input, PageHeading, ServerContentBlock, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { File, Folder } from 'lucide-react';
import { useState } from 'react';
import { address, type Backup, type Item, type Overview, refresh, useListing } from './api';
import { Problem } from './parts';
import Restore from './Restore';
import { useWords, why } from './words';
import { useAddress } from './step';

const join = (folder: string, name: string) => (folder ? `${folder}/${name}` : name);
const SHOWN = 300;

/** Inside a backup: folders, files, and what to do with the chosen ones. */
export default function Look({ backup, overview, onClose }: { backup: Backup; overview: Overview; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, dir, day } = useWords();
    const [folder, setFolder] = useAddress('folder');
    const [search, setSearch] = useState('');
    const [shown, setShown] = useState(SHOWN);
    const [picked, setPicked] = useState<ReadonlyMap<string, Item['kind']>>(new Map());
    const [restoring, setRestoring] = useState(false);
    const [packing, setPacking] = useState(false);
    const { data, error, isFetching, refetch } = useListing(uuid, backup.id, folder);
    const { may } = overview;
    const go = (to: string) => {
        setFolder(to);
        setSearch('');
        setShown(SHOWN);
    };
    const parts = folder ? folder.split('/') : [];
    const wanted = search.trim().toLocaleLowerCase();
    const items = (data?.items ?? []).filter((item) => item.name.toLocaleLowerCase().includes(wanted));
    // Something chosen in a chosen folder comes along anyway.
    const above = (path: string) => [...picked].some(([one, kind]) => kind === 'folder' && path.startsWith(`${one}/`));
    const pick = (path: string, kind: Item['kind'], on: boolean) => {
        const next = new Map([...picked].filter(([one]) => !(on && one.startsWith(`${path}/`))));
        if (on) next.set(path, kind);
        else next.delete(path);
        setPicked(next);
    };
    const pack = async () => {
        const [path, kind] = [...picked][0] ?? ['', 'folder' as const];
        setPacking(true);
        try {
            await http.post(`${address(uuid)}/${backup.id}/pack`, { path, folder: kind === 'folder', second: data?.second ?? false });
            await refresh(uuid);
            toast.success(t('packing'));
            onClose();
        } catch (error) {
            toast.error(why(error, t));
            setPacking(false);
        }
    };

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='bakplus-inside'>
                <PageHeading
                    title={day(backup.at, true)}
                    description={<span className='bakplus-quiet'>{backup.note ?? t('look_about')}</span>}
                    actions={
                        <Button isSecondary onClick={onClose}>
                            {t('leave')}
                        </Button>
                    }
                />
                <Card>
                    <div className='bakplus:grid bakplus:gap-4'>
                        <div className='bakplus-path'>
                            <nav aria-label={t('path')}>
                                <button type='button' onClick={() => go('')} disabled={!folder}>
                                    {t('root')}
                                </button>
                                {parts.map((part, at) => (
                                    <span key={parts.slice(0, at + 1).join('/')}>
                                        <span aria-hidden>/</span>
                                        <button type='button' disabled={at === parts.length - 1} onClick={() => go(parts.slice(0, at + 1).join('/'))}>
                                            <bdi>{part}</bdi>
                                        </button>
                                    </span>
                                ))}
                            </nav>
                            <Input aria-label={t('search')} placeholder={t('search')} value={search} onChange={(event) => setSearch(event.target.value)} />
                        </div>
                        {data?.second && <p className='bakplus:text-sm bakplus-quiet'>{t('from_second')}</p>}
                        {!data && !error ? (
                            <Spinner centered />
                        ) : !data ? (
                            <Problem text={why(error, t)} busy={isFetching} onAgain={() => void refetch()} />
                        ) : items.length === 0 ? (
                            <p className='bakplus-empty bakplus:py-8 bakplus:text-center bakplus:text-sm bakplus-quiet'>{t(wanted ? 'not_found' : 'folder_empty')}</p>
                        ) : (
                            <ul key={folder} className='bakplus-files'>
                                {items.slice(0, shown).map((item) => {
                                    const path = join(folder, item.name);
                                    return <Line key={item.name} item={item} chosen={picked.has(path) || above(path)} fixed={above(path)} mayPick={(may.restore || may.download) && item.kind !== 'other'} onOpen={() => go(path)} onPick={(on) => pick(path, item.kind, on)} />;
                                })}
                            </ul>
                        )}
                        {items.length > shown && (
                            <Button isSecondary size='small' className='bakplus:justify-self-center' onClick={() => setShown(shown + SHOWN)}>
                                {t('more', { count: items.length - shown })}
                            </Button>
                        )}
                        {data?.more && <p className='bakplus:text-sm bakplus-quiet'>{t('too_many')}</p>}
                    </div>
                </Card>
                {(may.restore || may.download) && (
                    <div className='bakplus-chosen' data-some={picked.size > 0 || undefined}>
                        <p className='bakplus:min-w-0 bakplus:grow bakplus:text-sm' aria-live='polite'>
                            {picked.size > 0 ? t('chosen', { count: picked.size }) : t('chosen_none')}
                            {may.download && picked.size > 1 && <span className='bakplus-quiet bakplus:block'>{t('download_one')}</span>}
                        </p>
                        {picked.size > 0 && (
                            <Button size='small' isSecondary onClick={() => setPicked(new Map())}>
                                {t('choose_none')}
                            </Button>
                        )}
                        {may.download && (
                            <Button size='small' isSecondary isLoading={packing} disabled={picked.size > 1} onClick={() => void pack()}>
                                {t(picked.size === 0 ? 'download_all' : 'download')}
                            </Button>
                        )}
                        {may.restore && (
                            <Button size='small' onClick={() => setRestoring(true)}>
                                {t(picked.size === 0 ? 'restore_all' : 'restore')}
                            </Button>
                        )}
                    </div>
                )}
                {restoring && <Restore backup={backup} data={overview} paths={[...picked.keys()]} second={data?.second ?? false} onClose={() => setRestoring(false)} onDone={onClose} />}
            </div>
        </ServerContentBlock>
    );
}

function Line({ item, chosen, fixed, mayPick, onOpen, onPick }: { item: Item; chosen: boolean; fixed: boolean; mayPick: boolean; onOpen: () => void; onPick: (on: boolean) => void }) {
    const { t, size, locale } = useWords();
    const at = item.modified === null ? null : new Date(typeof item.modified === 'number' ? item.modified * 1000 : item.modified);
    const Sign = item.kind === 'folder' ? Folder : File;
    return (
        <li className='bakplus-file' data-chosen={chosen || undefined}>
            {mayPick && (
                <span className='bakplus-pick'>
                    <Checkbox checked={chosen} disabled={fixed} aria-label={t('choose', { name: item.name })} onChange={onPick} />
                </span>
            )}
            {item.kind === 'folder' ? (
                <button type='button' className='bakplus-name' onClick={onOpen}>
                    <Sign aria-hidden size={18} />
                    <bdi>{item.name}</bdi>
                </button>
            ) : (
                <span className='bakplus-name'>
                    <Sign aria-hidden size={18} />
                    <bdi>{item.name}</bdi>
                </span>
            )}
            <span className='bakplus-file-size'>{item.kind === 'file' ? size(item.size) : ''}</span>
            <span className='bakplus-file-date'>{at && !Number.isNaN(at.getTime()) ? new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(at) : ''}</span>
        </li>
    );
}
