import { Button, Dialog, Select, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import { type Backup, useChanges } from './api';
import { Dot, Problem, type Tone } from './parts';
import { useWords, why } from './words';

const kinds = ['added', 'changed', 'removed'] as const;
const tones: Record<(typeof kinds)[number], Tone> = { added: 'good', changed: 'wait', removed: 'bad' };

/** What is different between two backups, the older one first. */
export default function Compare({ uuid, backup, all, onClose }: { uuid: string; backup: Backup; all: Backup[]; onClose: () => void }) {
    const { t, dir, day, number } = useWords();
    const others = all.filter((one) => one.id !== backup.id && !one.leaving && !one.missing);
    // Most want to know what happened since the one before.
    const [other, setOther] = useState<number | null>((others.find((one) => one.at < backup.at) ?? others[0])?.id ?? null);
    const [kind, setKind] = useState<(typeof kinds)[number] | null>(null);
    const { data, error, isFetching, refetch } = useChanges(uuid, backup.id, other);
    const shown = data?.changes.filter(([, one]) => kind === null || one === kind) ?? [];
    return (
        <Dialog open onClose={onClose} title={t('compare.title')}>
            <div dir={dir} className='bakplus-compare bakplus:grid bakplus:gap-4'>
                <div className='bakplus:grid bakplus:gap-1.5'>
                    <label htmlFor='bakplus-other' className='bakplus:text-sm'>
                        {t('compare.with', { date: day(backup.at) })}
                    </label>
                    <Select id='bakplus-other' value={other} options={others.map((one) => ({ value: one.id, label: one.note ? `${day(one.at, true)}, ${one.note}` : day(one.at, true) }))} onChange={(value) => setOther(Number(value))} />
                </div>
                {isFetching ? (
                    <Spinner centered />
                ) : !data ? (
                    <Problem text={error ? why(error, t) : t('compare.none')} onAgain={() => void refetch()} />
                ) : data.added + data.changed + data.removed === 0 ? (
                    <p className='bakplus:py-6 bakplus:text-center bakplus:text-sm bakplus-quiet'>{t('compare.same')}</p>
                ) : (
                    <>
                        <div className='bakplus-kinds' role='group' aria-label={t('compare.show')}>
                            {kinds.map((one) => (
                                <button key={one} type='button' aria-pressed={kind === one} disabled={data[one] === 0} onClick={() => setKind(kind === one ? null : one)}>
                                    <Dot tone={tones[one]} />
                                    {t(`compare.${one}`, { count: data[one], files: number(data[one]) })}
                                </button>
                            ))}
                        </div>
                        <ul className='bakplus-changes'>
                            {shown.map(([path, one]) => (
                                <li key={`${one} ${path}`}>
                                    <Dot tone={tones[one]} />
                                    <span className='bakplus:sr-only'>{t(`compare.is_${one}`)}</span>
                                    <bdi dir='ltr'>{path}</bdi>
                                </li>
                            ))}
                        </ul>
                        {data.more && <p className='bakplus:text-sm bakplus-quiet'>{t('compare.more')}</p>}
                    </>
                )}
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
