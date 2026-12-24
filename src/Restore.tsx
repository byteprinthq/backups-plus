import { Alert, Button, Dialog, http, Select, Switch, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { address, type Backup, type How, type Overview, refresh, useReady, type Wish } from './api';
import { Stopped, Ways } from './parts';
import { useWords, why } from './words';

interface Props {
    backup: Backup;
    data: Overview;
    /** Nothing: everything. */
    paths: string[];
    second: boolean;
    onClose: () => void;
    onDone?: () => void;
}

const HERE = 'here';

export default function Restore({ backup, data, paths, second, onClose, onDone }: Props) {
    const { uuid, name } = useCurrentServerRequired().attributes;
    const { t, dir, day } = useWords();
    const { may } = data;
    // The safety backup is known by its time in the list.
    const [now] = useState(() => new Date().toISOString());
    const all = paths.length === 0;
    const [how, setHow] = useState<How>('beside');
    const [safety, setSafety] = useState(true);
    const [stop, setStop] = useState(may.stop);
    const [start, setStart] = useState(may.start);
    const [databases, setDatabases] = useState<string[]>([]);
    const [server, setServer] = useState<string>(HERE);
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const { data: targets } = useQuery({
        queryKey: ['backups-plus', uuid, 'targets'],
        queryFn: async () => (await http.get<{ servers: { uuid: string; name: string; node: string }[] }>(`${address(uuid)}/targets`)).data.servers,
        enabled: may.download,
        staleTime: 60_000,
    });
    const elsewhere = server !== HERE;
    const target = elsewhere ? (targets?.find((one) => one.uuid === server)?.name ?? '') : name;
    const beside = how === 'beside';
    const { data: unready } = useReady(uuid, elsewhere ? server : null);
    const bases = elsewhere || beside ? [] : databases;
    const safe = safety || bases.length > 0;
    const stops = !beside && (all || stop || bases.length > 0);

    const go = async () => {
        setBusy(true);
        setStopped('');
        const wish: Wish = { paths, how, stop: stops, start, safety: safe, databases: bases, second, server: elsewhere ? server : null };
        try {
            await http.post(`${address(uuid)}/${backup.id}/restore`, wish);
            await refresh(uuid);
            if (elsewhere) toast.success(t('back.elsewhere_done', { name: target }));
            onClose();
            onDone?.();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };

    return (
        <Dialog open onClose={onClose} title={all ? t('back.title_all') : t('back.title', { count: paths.length })} preventExternalClose={busy}>
            <div dir={dir} className='bakplus-restore bakplus:grid bakplus:gap-5'>
                {!all && (
                    <ul className='bakplus-paths' aria-label={t('back.what')}>
                        {paths.slice(0, 6).map((path) => (
                            <li key={path}>
                                <bdi dir='ltr'>{path}</bdi>
                            </li>
                        ))}
                        {paths.length > 6 && <li>{t('more', { count: paths.length - 6 })}</li>}
                    </ul>
                )}
                <Ways<How>
                    name='bakplus-how'
                    label={t('back.how')}
                    value={how}
                    onChange={setHow}
                    ways={[
                        { value: 'beside', label: t('back.beside'), about: t('back.beside_text') },
                        { value: 'over', label: t('back.over'), about: t(all ? 'back.over_all_text' : 'back.over_text') },
                        { value: 'newer', label: t('back.newer'), about: t('back.newer_text') },
                        ...(all ? [{ value: 'exact' as const, label: t('back.exact'), about: t(may.exact ? 'back.exact_text' : 'back.exact_right'), disabled: !may.exact }] : []),
                    ]}
                />
                {may.download && targets && targets.length > 0 && (
                    <div className='bakplus:grid bakplus:gap-1.5'>
                        <label htmlFor='bakplus-target' className='bakplus:text-sm bakplus:font-medium'>
                            {t('back.where')}
                        </label>
                        <Select id='bakplus-target' value={server} options={[{ value: HERE, label: t('back.here') }, ...targets.map((one) => ({ value: one.uuid, label: one.name }))]} onChange={(value) => setServer(String(value))} />
                    </div>
                )}
                {!beside && (
                    <div className='bakplus-switches'>
                        {/* What cannot be chosen is no switch: it is said. */}
                        {bases.length === 0 ? <Switch checked={safety} disabled={busy} onChange={setSafety} label={t('back.safety')} description={t('back.safety_text')} /> : <p className='bakplus:text-sm'>{t('back.safety_always')}</p>}
                        {all || bases.length > 0 ? <p className='bakplus:text-sm'>{t('back.stop_always')}</p> : <Switch checked={stop} disabled={busy} onChange={setStop} label={t('back.stop')} description={t('back.stop_text')} />}
                        {stops && <Switch checked={start} disabled={busy || !may.start} onChange={setStart} label={t('back.start')} />}
                        {!elsewhere &&
                            may.databases &&
                            backup.databases.map((one) => (
                                <Switch key={one} checked={databases.includes(one)} disabled={busy} onChange={(on) => setDatabases(on ? [...databases, one] : databases.filter((name) => name !== one))} label={t('back.database', { name: one })} description={t('back.database_text')} />
                            ))}
                    </div>
                )}
                <div className='bakplus-summary' role='status'>
                    <p>{t(all ? 'sum.all' : 'sum.some', { count: paths.length, date: day(backup.at), server: target })}</p>
                    <p>{t(`sum.${how}`)}</p>
                    {!beside && <p>{safe ? t('sum.safe', { when: day(now) }) : t('sum.unsafe')}</p>}
                </div>
                {unready && (
                    <Alert type='warning' className='bakplus-unready'>
                        {unready}
                    </Alert>
                )}
                <Stopped text={stopped} />
            </div>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button isLoading={busy} disabled={Boolean(unready)} color={how === 'exact' || (!beside && !safe) ? 'red' : undefined} onClick={() => void go()}>
                        {t('restore')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
