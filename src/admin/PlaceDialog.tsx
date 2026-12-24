import { Button, Dialog, Input, NumberInput, PasswordInput, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Dot, Field, inSight, Stopped, toFirstWrong, Ways } from '../parts';
import { useWords, why } from '../words';
import { type Config, type Kind, type Place, refresh, type Setup, type Sheet, type Tested, tried } from './api';
import Key from './Key';

type Answer = { id: number; sheet: Sheet | null; nodes: Tested[] };

/** A place, tried before it is saved. A new one ends with its key, which is shown this once. */
export default function PlaceDialog({ setup, place, onClose }: { setup: Setup; place?: Place; onClose: () => void }) {
    const { t, dir } = useWords();
    const [kind, setKind] = useState<Kind>(place?.kind ?? 'local');
    const [name, setName] = useState(place?.name ?? '');
    const [configs, setConfigs] = useState<Record<Kind, Config>>({ local: { folder: 'backups' }, s3: { address: '', region: '', in_path: true }, sftp: { host: '', port: 22, user: '', folder: 'backups' }, ...(place && { [place.kind]: place.config }) });
    const [withKey, setWithKey] = useState(false);
    const [nodes, setNodes] = useState(place?.nodes ?? []);
    const [eggs, setEggs] = useState(place?.eggs ?? []);
    const [second, setSecond] = useState<number>(place?.second_id ?? 0);
    const [active, setActive] = useState(place?.active ?? true);
    const [old, setOld] = useState('');
    const [oldDumps, setOldDumps] = useState('');
    const [wrong, setWrong] = useState<{ text: string; nodes: Tested[] } | null>(null);
    const [machine, setMachine] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [made, setMade] = useState<{ id: number; sheet: Sheet } | null>(null);
    const [step, setStep] = useState<[number, number] | null>(null);
    const [slow, setSlow] = useState(false);
    /** The sentences at the fields come after the first try, not while somebody is still typing. */
    const [checked, setChecked] = useState(false);
    const config = configs[kind];
    const set = (some: Config) => setConfigs({ ...configs, [kind]: { ...config, ...some } });
    const text = (key: string) => String(config[key] ?? '');
    const kept = place ? t('admin.secret_stays') : undefined;

    const need = (key: string) => (text(key).trim() === '' ? t('admin.need') : false);
    const wrongs: Record<string, string | false> = {
        name: name.trim() === '' && t('admin.need_name'),
        ...(kind === 'local' && { folder: !/^[a-z0-9-]+$/.test(text('folder')) && t('admin.need_folder') }),
        ...(kind === 's3' && {
            address: !/^https?:\/\/[^/?#\s]+\/[^?#\s]+$/.test(text('address')) && t('admin.need_address'),
            own: text('address').startsWith('http://') && config.own_network !== true && t('admin.need_https'),
            key: !place && need('key'),
            secret: !place && need('secret'),
        }),
        ...(kind === 'sftp' && {
            host: (text('host') === '' || /[\s/]/.test(text('host'))) && t('admin.need_host'),
            user: need('user'),
            [withKey ? 'key' : 'password']: !place && need(withKey ? 'key' : 'password'),
            folder: need('folder'),
        }),
    };
    const wrongAt = (field: string) => checked && wrongs[field];

    const save = async (confirmed?: string) => {
        setChecked(true);
        if (Object.values(wrongs).some(Boolean)) return toFirstWrong();
        setBusy(true);
        setWrong(null);
        setMachine(null);
        const sent = confirmed ? { ...config, host_key: confirmed } : config;
        const body = { kind, name: name.trim(), config: sent, nodes, eggs, second_id: second || null, active, encryption: old.trim() || null, dumps: oldDumps.trim() || null };
        try {
            const data = await tried<Answer>(place ? 'patch' : 'post', place ? `/places/${place.id}` : '/places', body, (done, of, late) => {
                setStep([done, of]);
                setSlow(late);
            });
            void refresh();
            const silent = data.nodes.filter((node) => !node.ok);
            if (silent.length > 0) toast.warning(t('admin.some_nodes', { names: silent.map((node) => node.node).join(', ') }), { description: silent[0]?.message ?? undefined });
            if (data.sheet) {
                setMade({ id: data.id, sheet: data.sheet });
                return;
            }
            toast.success(t('admin.saved'));
            onClose();
        } catch (error) {
            const answer = (error as { response?: { data?: { code?: string; more?: { host_key?: string }; nodes?: Tested[] } } }).response?.data;
            if ((answer?.code === 'host_unknown' || answer?.code === 'host_changed') && answer.more?.host_key) setMachine(answer.more.host_key);
            setWrong({ text: why(error, t), nodes: answer?.nodes ?? [] });
        } finally {
            setBusy(false);
            setStep(null);
            setSlow(false);
        }
    };

    if (made) return <Key id={made.id} sheet={made.sheet} onClose={onClose} />;
    return (
        <Dialog open onClose={onClose} title={place ? place.name : t('admin.add')} preventExternalClose={busy}>
            <form
                noValidate
                id='bakplus-form-placedialog1'
                dir={dir}
                className='bakplus-place-form bakplus:grid bakplus:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void save();
                }}
            >
                {!place && (
                    <Ways<Kind>
                        name='bakplus-place-kind'
                        label={t('admin.kind')}
                        value={kind}
                        onChange={(next) => {
                            setKind(next);
                            setWrong(null);
                            setMachine(null);
                        }}
                        ways={(['local', 's3', 'sftp'] as const).map((one) => ({ value: one, label: t(`admin.kind_${one}`), about: t(`admin.kind_${one}_text`) }))}
                    />
                )}
                <Field id='bakplus-p-name' label={t('admin.name')} help={t('admin.name_help')} wrong={wrongAt('name')}>
                    <Input id='bakplus-p-name' value={name} maxLength={80} aria-describedby='bakplus-p-name-help' onChange={(event) => setName(event.target.value)} />
                </Field>
                {kind === 'local' && (
                    <Field id='bakplus-p-folder' label={t('admin.folder')} help={t('admin.folder_help')} wrong={wrongAt('folder')}>
                        <Input id='bakplus-p-folder' dir='ltr' maxLength={60} value={text('folder')} aria-describedby='bakplus-p-folder-help' onChange={(event) => set({ folder: event.target.value.toLowerCase() })} />
                    </Field>
                )}
                {kind === 's3' && (
                    <>
                        <Field id='bakplus-p-address' label={t('admin.address')} help={t('admin.address_help')} wrong={wrongAt('address')}>
                            <Input id='bakplus-p-address' dir='ltr' placeholder='https://s3.example.com/bucket/folder' value={text('address')} aria-describedby='bakplus-p-address-help' onChange={(event) => set({ address: event.target.value.trim() })} />
                        </Field>
                        {text('address').startsWith('http://') && (
                            <div className='bakplus-field' data-wrong={wrongAt('own') ? '' : undefined}>
                                <Switch checked={config.own_network === true} onChange={(on) => set({ own_network: on })} label={t('admin.own_network')} description={t('admin.own_network_help')} />
                                <Stopped text={wrongAt('own') || ''} />
                            </div>
                        )}
                        <Field id='bakplus-p-region' label={t('admin.region')}>
                            <Input id='bakplus-p-region' dir='ltr' placeholder='eu-central-1' value={text('region')} onChange={(event) => set({ region: event.target.value.trim() })} />
                        </Field>
                        <Field id='bakplus-p-access' label={t('admin.access')} help={kept} wrong={wrongAt('key')}>
                            <Input id='bakplus-p-access' dir='ltr' autoComplete='off' value={text('key')} onChange={(event) => set({ key: event.target.value.trim() })} />
                        </Field>
                        <Field id='bakplus-p-secret' label={t('admin.secret')} help={kept} wrong={wrongAt('secret')}>
                            <PasswordInput id='bakplus-p-secret' dir='ltr' autoComplete='new-password' value={text('secret')} onValueChange={(value) => set({ secret: value.trim() })} />
                        </Field>
                        <Switch checked={config.in_path !== false} onChange={(on) => set({ in_path: on })} label={t('admin.in_path')} description={t('admin.in_path_help')} />
                    </>
                )}
                {kind === 'sftp' && (
                    <>
                        <div className='bakplus-host'>
                            <Field id='bakplus-p-host' label={t('admin.host')} wrong={wrongAt('host')}>
                                <Input id='bakplus-p-host' dir='ltr' placeholder='backup.example.com' value={text('host')} onChange={(event) => set({ host: event.target.value.trim(), host_key: '' })} />
                            </Field>
                            <Field id='bakplus-p-port' label={t('admin.port')}>
                                <NumberInput id='bakplus-p-port' min={1} max={65535} value={Number(config.port ?? 22)} format={{ useGrouping: false }} onValueChange={(port) => set({ port: port ?? 22, host_key: '' })} />
                            </Field>
                        </div>
                        <Field id='bakplus-p-user' label={t('admin.user')} wrong={wrongAt('user')}>
                            <Input id='bakplus-p-user' dir='ltr' autoComplete='off' value={text('user')} onChange={(event) => set({ user: event.target.value })} />
                        </Field>
                        <Switch checked={withKey} onChange={setWithKey} label={t('admin.with_key')} />
                        {withKey ? (
                            <>
                                <Field id='bakplus-p-private' label={t('admin.private')} help={kept} wrong={wrongAt('key')}>
                                    <TextArea id='bakplus-p-private' dir='ltr' rows={4} spellCheck={false} placeholder='-----BEGIN OPENSSH PRIVATE KEY-----' value={text('key')} onChange={(event) => set({ key: event.target.value, password: '' })} />
                                </Field>
                                <Field id='bakplus-p-phrase' label={t('admin.phrase')}>
                                    <PasswordInput id='bakplus-p-phrase' dir='ltr' autoComplete='new-password' value={text('passphrase')} onValueChange={(value) => set({ passphrase: value })} />
                                </Field>
                            </>
                        ) : (
                            <Field id='bakplus-p-password' label={t('admin.password')} help={kept} wrong={wrongAt('password')}>
                                <PasswordInput id='bakplus-p-password' dir='ltr' autoComplete='new-password' value={text('password')} onValueChange={(value) => set({ password: value, key: '' })} />
                            </Field>
                        )}
                        <Field id='bakplus-p-far' label={t('admin.far')} help={t('admin.far_help')} wrong={wrongAt('folder')}>
                            <Input id='bakplus-p-far' dir='ltr' value={text('folder')} aria-describedby='bakplus-p-far-help' onChange={(event) => set({ folder: event.target.value })} />
                        </Field>
                    </>
                )}
                <details className='bakplus-extra' open={place !== undefined || undefined}>
                    <summary>{t('admin.who')}</summary>
                    <div className='bakplus:grid bakplus:gap-5 bakplus:pt-4'>
                        <Field id='bakplus-p-nodes' label={t('admin.nodes')} help={t('admin.nodes_help')}>
                            <Select id='bakplus-p-nodes' multiple value={nodes} placeholder={t('admin.all_nodes')} options={setup.nodes.map((node) => ({ value: node.id, label: node.name }))} onChange={(all) => setNodes(all.map(Number))} />
                        </Field>
                        <Field id='bakplus-p-eggs' label={t('admin.eggs')} help={t('admin.eggs_help')}>
                            <Select id='bakplus-p-eggs' multiple value={eggs} placeholder={t('admin.all_eggs')} options={setup.eggs.map((egg) => ({ value: egg.id, label: egg.name }))} onChange={(all) => setEggs(all.map(Number))} />
                        </Field>
                        <Field id='bakplus-p-second' label={t('admin.second')} help={t('admin.second_help')}>
                            <Select id='bakplus-p-second' value={second} options={[{ value: 0, label: t('admin.no_second') }, ...setup.places.filter((one) => one.id !== place?.id).map((one) => ({ value: one.id, label: one.name }))]} onChange={(id) => setSecond(Number(id))} />
                        </Field>
                        <Switch checked={active} onChange={setActive} label={t('admin.active')} description={t('admin.active_help')} />
                        {!place && (
                            <Field id='bakplus-p-old' label={t('admin.old_key')} help={t('admin.old_key_help')}>
                                <Input id='bakplus-p-old' dir='ltr' autoComplete='off' spellCheck={false} value={old} aria-describedby='bakplus-p-old-help' onChange={(event) => setOld(event.target.value)} />
                            </Field>
                        )}
                        {!place && old.trim() !== '' && (
                            <Field id='bakplus-p-dumps' label={t('admin.old_dumps')} help={t('admin.old_dumps_help')}>
                                <Input id='bakplus-p-dumps' dir='ltr' autoComplete='off' spellCheck={false} value={oldDumps} aria-describedby='bakplus-p-dumps-help' onChange={(event) => setOldDumps(event.target.value)} />
                            </Field>
                        )}
                    </div>
                </details>
                {step && (step[1] > 1 || slow) && (
                    <p role='status' className='bakplus:text-sm bakplus-quiet'>
                        {step[1] > 1 && t('admin.testing', { done: Math.min(...step), of: step[1] })} {slow && t('admin.testing_slow')}
                    </p>
                )}
                {wrong && (
                    <div key={wrong.text} ref={inSight} role='alert' className='bakplus-wrong bakplus:grid bakplus:gap-3 bakplus:text-sm'>
                        <p className='bakplus:flex bakplus:items-baseline bakplus:gap-2'>
                            <Dot tone={machine ? 'wait' : 'bad'} />
                            <span className='bakplus:min-w-0'>{wrong.text}</span>
                        </p>
                        {machine && (
                            <>
                                <code dir='ltr' className='bakplus:break-all'>
                                    {machine}
                                </code>
                                <Button size='small' isSecondary className='bakplus:justify-self-start' isLoading={busy} onClick={() => void save(machine)}>
                                    {t('admin.trust')}
                                </Button>
                            </>
                        )}
                    </div>
                )}
            </form>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button isSecondary disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' form='bakplus-form-placedialog1' isLoading={busy}>
                        {t('admin.test_save')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
