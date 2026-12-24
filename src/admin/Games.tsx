import { Button, Card, http, Input, Select, TextArea, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Field } from '../parts';
import { useWords, why } from '../words';
import { base, refresh, type Setup } from './api';

interface Row {
    eggs: number[];
    before: string;
    wait: string;
    after: string;
}
const lines = (text: string) => text.split('\n').map((line) => line.trim()).filter(Boolean);

/** What a running game is told before and after a backup, for eggs we do not know. */
export default function Games({ setup }: { setup: Setup }) {
    const { t } = useWords();
    const [rows, setRows] = useState<Row[]>(() => setup.games.map((game) => ({ eggs: game.eggs, before: game.before.join('\n'), wait: game.wait ?? '', after: game.after.join('\n') })));
    const [busy, setBusy] = useState(false);
    const change = (at: number, some: Partial<Row>) => setRows(rows.map((row, nth) => (nth === at ? { ...row, ...some } : row)));
    const save = async () => {
        setBusy(true);
        try {
            await http.put(`${base}/games`, { games: rows.map((row) => ({ eggs: row.eggs, before: lines(row.before), wait: row.wait.trim() || null, after: lines(row.after) })) });
            await refresh();
            toast.success(t('admin.saved'));
        } catch (error) {
            toast.error(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <div className='bakplus-games bakplus:grid bakplus:gap-4'>
            <p className='bakplus:text-sm bakplus-quiet'>{t('admin.games_text')}</p>
            {rows.map((row, at) => (
                <Card key={at}>
                    <div className='bakplus:grid bakplus:gap-4'>
                        <Field id={`bakplus-g-eggs-${at}`} label={t('admin.eggs')}>
                            <Select id={`bakplus-g-eggs-${at}`} multiple value={row.eggs} options={setup.eggs.map((egg) => ({ value: egg.id, label: egg.name }))} onChange={(eggs) => change(at, { eggs: eggs.map(Number) })} />
                        </Field>
                        <div className='bakplus:grid bakplus:gap-4 bakplus:sm:grid-cols-2'>
                            <Field id={`bakplus-g-before-${at}`} label={t('admin.before_backup')} help={t('admin.before_help')}>
                                <TextArea id={`bakplus-g-before-${at}`} dir='ltr' rows={3} spellCheck={false} placeholder={'save-off\nsave-all flush'} value={row.before} onChange={(event) => change(at, { before: event.target.value })} />
                            </Field>
                            <Field id={`bakplus-g-after-${at}`} label={t('admin.after_backup')} help={t('admin.after_help')}>
                                <TextArea id={`bakplus-g-after-${at}`} dir='ltr' rows={3} spellCheck={false} placeholder='save-on' value={row.after} onChange={(event) => change(at, { after: event.target.value })} />
                            </Field>
                        </div>
                        <Field id={`bakplus-g-wait-${at}`} label={t('admin.wait')} help={t('admin.wait_help')}>
                            <Input id={`bakplus-g-wait-${at}`} dir='ltr' placeholder='Saved the game' value={row.wait} onChange={(event) => change(at, { wait: event.target.value })} />
                        </Field>
                        <Button size='small' isSecondary className='bakplus:justify-self-start' onClick={() => setRows(rows.filter((_, nth) => nth !== at))}>
                            {t('admin.remove')}
                        </Button>
                    </div>
                </Card>
            ))}
            <div className='bakplus:flex bakplus:flex-wrap bakplus:gap-2'>
                <Button isSecondary onClick={() => setRows([...rows, { eggs: [], before: '', wait: '', after: '' }])}>
                    {t('admin.game_add')}
                </Button>
                {rows.length + setup.games.length > 0 && (
                    <Button isLoading={busy} disabled={rows.some((row) => row.eggs.length === 0)} onClick={() => void save()}>
                        {t('save')}
                    </Button>
                )}
            </div>
        </div>
    );
}
