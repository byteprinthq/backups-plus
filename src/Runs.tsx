import { Button, Card, Dialog, http, ProgressBar, toast, useCurrentUser } from '@pterodactyl/sdk';
import { X } from 'lucide-react';
import { useState } from 'react';
import { address, isBusy, type May, refresh, type Run } from './api';
import { Dot, Stopped } from './parts';
import { useWords, why } from './words';

const PUT_AWAY = 'bakplus-seen';
const seenBefore = (): number[] => {
    try {
        return JSON.parse(localStorage.getItem(PUT_AWAY) ?? '[]') as number[];
    } catch {
        return [];
    }
};

/** What is going on, and what became of the last things people waited for. */
export default function Runs({ uuid, runs, may }: { uuid: string; runs: Run[]; may: May }) {
    const [seen, setSeen] = useState(seenBefore);
    const putAway = (id: number) => {
        const next = [...seen, id].slice(-100);
        setSeen(next);
        try {
            localStorage.setItem(PUT_AWAY, JSON.stringify(next));
        } catch {
            // Private windows may refuse; it is only put away until the page is loaded again then.
        }
    };
    const busy = runs.filter((run) => isBusy(run) && run.kind !== 'forget' && run.kind !== 'mark');
    // A backup that went well shows in the list, and one that failed above it. Everything else is told.
    const over = runs.filter((run) => !isBusy(run) && !seen.includes(run.id) && ((run.status === 'failed' && run.kind !== 'backup') || (run.status === 'done' && (run.kind === 'restore' || run.kind === 'download')))).slice(0, 3);
    if (busy.length + over.length === 0) return null;
    return (
        <div className='bakplus-runs bakplus:grid bakplus:gap-3' aria-live='polite'>
            {busy.map((run) => (
                <Busy key={run.id} uuid={uuid} run={run} may={may} />
            ))}
            {over.map((run) => (
                <Over key={run.id} uuid={uuid} run={run} may={may} onSeen={() => putAway(run.id)} />
            ))}
        </div>
    );
}

function Busy({ uuid, run, may }: { uuid: string; run: Run; may: May }) {
    const { t, percent } = useWords();
    const [asked, setAsked] = useState(false);
    const stop = async () => {
        setAsked(true);
        try {
            await http.post(`${address(uuid)}/runs/${run.id}/stop`);
            await refresh(uuid);
        } catch (error) {
            setAsked(false);
            toast.error(why(error, t));
        }
    };
    const mayStop = { backup: may.make, restore: may.restore, download: may.download, forget: false, mark: false }[run.kind];
    const step = run.status === 'waiting' ? t('step.waiting') : t(`step.${run.step}`);
    return (
        <Card className='bakplus-busy'>
            <div className='bakplus:grid bakplus:gap-3'>
                <div className='bakplus:flex bakplus:items-start bakplus:justify-between bakplus:gap-3'>
                    <div className='bakplus:min-w-0'>
                        <p className='bakplus:font-medium'>{t(`run.${run.kind}`)}</p>
                        <p className='bakplus:truncate bakplus:text-sm bakplus-quiet'>
                            {run.stopping ? t('step.stopping') : step} {run.now && <bdi dir='ltr'>{run.now}</bdi>}
                        </p>
                        {run.retry && (
                            <p className='bakplus:text-sm bakplus-quiet'>
                                {t('retry', { try: run.retry.try, of: run.retry.of })} <span>{run.retry.message}</span>
                            </p>
                        )}
                    </div>
                    {mayStop && (
                        <Button size='small' isSecondary disabled={asked || run.stopping} onClick={() => void stop()}>
                            {t('stop')}
                        </Button>
                    )}
                </div>
                <div className='bakplus:flex bakplus:items-center bakplus:gap-3'>
                    <ProgressBar className='bakplus:grow' tone='accent' value={run.percent ?? 0} label={t(`run.${run.kind}`)} />
                    <span className='bakplus:w-10 bakplus:text-end bakplus:text-sm bakplus:tabular-nums'>{run.percent === null ? '' : percent(run.percent)}</span>
                </div>
            </div>
        </Card>
    );
}

function Over({ uuid, run, may, onSeen }: { uuid: string; run: Run; may: May; onSeen: () => void }) {
    const { t, day } = useWords();
    const me = useCurrentUser()?.id;
    const [busy, setBusy] = useState(false);
    const failed = run.status === 'failed';
    const fetch = async () => {
        setBusy(true);
        try {
            const { data } = await http.get<{ url: string }>(`${address(uuid)}/runs/${run.id}/link`);
            window.location.assign(data.url);
        } catch (error) {
            toast.error(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    const lost = run.not_held;
    const text = lost
        ? t('over.not_held')
        : failed
        ? t(`over.${run.kind}_failed`, { reason: run.message ?? '' })
        : run.kind === 'download'
          ? t('over.download', { name: run.name ?? '' })
          : run.to
            ? t('over.beside', { folder: run.to })
            : t('over.restore', { date: run.made ? day(run.made) : '' });
    return (
        <Card className='bakplus-over'>
            <div className='bakplus:flex bakplus:items-center bakplus:gap-3'>
                <div className='bakplus:grid bakplus:min-w-0 bakplus:grow bakplus:gap-1 bakplus:text-sm'>
                    <p className='bakplus:flex bakplus:items-baseline bakplus:gap-2'>
                        <Dot tone={failed ? 'bad' : 'good'} />
                        <span className='bakplus:min-w-0 bakplus:break-words'>{text}</span>
                    </p>
                    {lost && <Lost uuid={uuid} run={run} lost={lost} may={may} />}
                    {run.not_back.length > 0 && <p className='bakplus:ps-4'>{t('over.not_back', { names: run.not_back.join(', ') })}</p>}
                    {!lost && run.safety_at && <p className='bakplus:ps-4 bakplus-quiet'>{t('over.safety', { date: day(run.safety_at) })}</p>}
                    {run.remarks.map((remark) => (
                        <p key={remark} className='bakplus:ps-4 bakplus-quiet'>
                            {remark}
                        </p>
                    ))}
                </div>
                {!failed && run.kind === 'download' && (run.user === null || me === undefined || run.user === me) && (
                    <Button size='small' isLoading={busy} onClick={() => void fetch()}>
                        {t('download')}
                    </Button>
                )}
                <button type='button' className='bakplus-more' aria-label={t('put_away')} onClick={onSeen}>
                    <X aria-hidden size={18} />
                </button>
            </div>
        </Card>
    );
}

/** Nothing was changed yet: these files would be gone for good. The person decides, and only about these. */
function Lost({ uuid, run, lost, may }: { uuid: string; run: Run; lost: NonNullable<Run['not_held']>; may: May }) {
    const { t } = useWords();
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [stopped, setStopped] = useState('');
    const go = async () => {
        setBusy(true);
        setStopped('');
        try {
            await http.post(`${address(uuid)}/runs/${run.id}/anyway`);
            await refresh(uuid);
            setAsking(false);
        } catch (error) {
            setStopped(why(error, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <div className='bakplus:grid bakplus:gap-2 bakplus:ps-4'>
            {lost.count > 0 && <p>{t('over.lost', { count: lost.count })}</p>}
            <ul className='bakplus-going'>
                {lost.files.map((file) => (
                    <li key={file}>
                        <bdi dir='ltr'>{file}</bdi>
                    </li>
                ))}
            </ul>
            {lost.hidden > 0 && <p className='bakplus-quiet'>{t('over.lost_hidden', { count: lost.hidden })}</p>}
            {lost.unseen > 0 && <p className='bakplus-quiet'>{t('over.lost_unseen', { count: lost.unseen })}</p>}
            {may.restore && may.exact && (
                <Button size='small' isSecondary className='bakplus:justify-self-start' onClick={() => setAsking(true)}>
                    {t('over.anyway')}
                </Button>
            )}
            {asking && (
                <Dialog.Confirm open title={t('over.anyway_ask')} confirm={t('over.anyway')} pending={busy} onClose={() => setAsking(false)} onConfirmed={() => void go()}>
                    <span className='bakplus-ask'>{t('over.anyway_text')}</span> <Stopped text={stopped} />
                </Dialog.Confirm>
            )}
        </div>
    );
}
