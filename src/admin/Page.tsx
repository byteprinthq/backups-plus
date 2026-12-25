import { Alert, Button, Card, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Problem, Wordless } from '../parts';
import { useWords, why } from '../words';
import { useSetup } from './api';
import Games from './Games';
import PlaceDialog from './PlaceDialog';
import Places from './Places';
import Servers from './Servers';
import { useAddress } from '../step';

const tabs = ['servers', 'places', 'games'] as const;

export default function Page() {
    const { t, ready, wordless, dir } = useWords();
    const { data, error, isFetching, refetch } = useSetup();
    const [asked, setTab] = useAddress('tab');
    const tab = tabs.find((one) => one === asked) ?? 'servers';
    const [first, setFirst] = useState(false);
    const none = data?.places.length === 0;
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='bakplus-admin'>
                <PageHeading title={t('title')} description={<span className='bakplus-quiet'>{t('admin.about')}</span>} />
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
                ) : none ? (
                    <Card>
                        <Empty className='bakplus-none'>
                            <EmptyHeader>
                                <EmptyTitle>{t('admin.none')}</EmptyTitle>
                                <EmptyDescription className='bakplus-quiet'>{t('admin.none_text')}</EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                {data.nodes.every((node) => node.trouble) ? <Problem text={data.nodes[0]?.trouble ?? t('admin.no_nodes')} /> : <Button onClick={() => setFirst(true)}>{t('admin.add')}</Button>}
                            </EmptyContent>
                        </Empty>
                    </Card>
                ) : (
                    <div className='bakplus:grid bakplus:gap-5'>
                        {data.places.some((place) => !place.key_kept) && (
                            <Alert type='warning' className='bakplus-keys'>
                                {t('admin.key_missing', { names: data.places.filter((place) => !place.key_kept).map((place) => place.name).join(', ') })}
                            </Alert>
                        )}
                        <div role='tablist' aria-label={t('title')} className='bakplus-tabs'>
                            {tabs.map((one) => (
                                <button key={one} id={`bakplus-tab-${one}`} type='button' role='tab' aria-selected={tab === one} aria-controls='bakplus-panel' tabIndex={tab === one ? 0 : -1} onClick={() => setTab(one)} onKeyDown={(event) => {
                                    const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
                                    if (!step) return;
                                    const next = tabs[(tabs.indexOf(tab) + (dir === 'rtl' ? -step : step) + tabs.length) % tabs.length] ?? tab;
                                    setTab(next, true);
                                    document.getElementById(`bakplus-tab-${next}`)?.focus();
                                }}>
                                    {t(`admin.tab_${one}`)}
                                </button>
                            ))}
                        </div>
                        <div id='bakplus-panel' role='tabpanel' aria-labelledby={`bakplus-tab-${tab}`} key={tab} className='bakplus-rise'>
                            {tab === 'servers' ? <Servers setup={data} /> : tab === 'places' ? <Places setup={data} /> : <Games setup={data} />}
                        </div>
                    </div>
                )}
                {data && first && <PlaceDialog setup={data} onClose={() => setFirst(false)} />}
            </div>
        </PageContentBlock>
    );
}
