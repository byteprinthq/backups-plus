import { Button, Dialog, http, Switch, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Stopped } from '../parts';
import { useWords, why } from '../words';
import { base, refresh, type Sheet } from './api';

/** Browsers only offer the clipboard on https; without it a file still works. */
const copy = async (text: string) => {
    await navigator.clipboard.writeText(text);
};

export default function Key({ id, sheet, onClose }: { id: number; sheet: Sheet; onClose: () => void }) {
    const { t, dir } = useWords();
    // Only the key is needed: the ones of the nodes come from it. They stand there for the day nobody wants to calculate.
    const text = [
        sheet.name,
        '',
        `${t('admin.sheet_key')}: ${sheet.key}`,
        `${t('admin.sheet_databases')}: ${sheet.databases}`,
        ...sheet.parts.flatMap((part) => ['', t('admin.sheet_part', { node: part.node ?? '?', folder: part.folder }), part.key]),
    ].join('\n');
    const [kept, setKept] = useState(false);
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const done = async () => {
        setBusy(true);
        setStopped('');
        try {
            if (kept) await http.post(`${base}/places/${id}/kept`);
            await refresh();
            onClose();
        } catch (error) {
            setStopped(why(error, t));
            setBusy(false);
        }
    };
    const save = () => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([`${text}\n`], { type: 'text/plain' }));
        link.download = 'backup-keys.txt';
        link.click();
        URL.revokeObjectURL(link.href);
    };
    return (
        <Dialog open onClose={() => undefined} title={t('admin.key_title')} hideCloseIcon preventExternalClose>
            <div dir={dir} className='bakplus-key bakplus:grid bakplus:gap-5'>
                <p className='bakplus:text-sm'>{t('admin.key_text')}</p>
                <dl className='bakplus-sheet'>
                    <div>
                        <dt>{t('admin.sheet_key')}</dt>
                        <dd dir='ltr'>{sheet.key}</dd>
                    </div>
                    <div>
                        <dt>{t('admin.sheet_databases')}</dt>
                        <dd dir='ltr'>{sheet.databases}</dd>
                    </div>
                    {sheet.parts.map((part) => (
                        <div key={part.number}>
                            <dt>{t('admin.sheet_part', { node: part.node ?? '?', folder: part.folder })}</dt>
                            <dd dir='ltr'>{part.key}</dd>
                        </div>
                    ))}
                </dl>
                <div className='bakplus:flex bakplus:flex-wrap bakplus:gap-2'>
                    <Button isSecondary size='small' onClick={() => void copy(text).then(() => toast.success(t('admin.copied'))).catch(() => toast.error(t('admin.copy_failed')))}>
                        {t('admin.copy')}
                    </Button>
                    <Button isSecondary size='small' onClick={save}>
                        {t('admin.key_file')}
                    </Button>
                </div>
                <Switch checked={kept} onChange={setKept} label={t('admin.key_kept')} />
                <Stopped text={stopped} />
            </div>
            <Dialog.Footer>
                <div dir={dir} className='bakplus-foot'>
                    <Button disabled={!kept} isLoading={busy} onClick={() => void done()}>
                        {t('admin.done')}
                    </Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
