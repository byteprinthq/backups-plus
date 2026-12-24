import { http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { ago, bytes, day, fill, percent, type Texts, type Values } from './texts';

const NAME = 'ext-backups-plus::ui';

const load = async (language: string): Promise<Texts> => {
    const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
    return data[language]?.[NAME] ?? {};
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. People would read the names
 * of the words then, so in that case each language is asked for by itself.
 */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const missing = t('title') === 'title';
    const language = locale.toLowerCase().slice(0, 2);
    const { data, isError, refetch } = useQuery({
        queryKey: ['backups-plus', 'words', language],
        queryFn: async () => Promise.all([language === 'en' ? {} : load(language).catch(() => ({})), load('en')]),
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: missing && ready,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const dir = /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined;
    return {
        t: missing ? (key: string, values?: Values) => (data ? fill(data, key, values, locale) : '') : t,
        ready: !missing || data !== undefined,
        /** Not one word could be had, not even in English. */
        wordless: missing && data === undefined && isError ? () => void refetch() : null,
        locale,
        /** The panel does not turn its pages round by itself. */
        dir,
        ago: (date: string) => ago(date, locale),
        day: (date: string, begins = false) => day(date, locale, begins),
        size: (size: number) => bytes(size, locale),
        percent: (value: number) => percent(value, locale),
        number: (value: number) => new Intl.NumberFormat(locale).format(value),
    };
}

export type Words = ReturnType<typeof useWords>;

/** A plain refusal comes in `message`, one of the panel in `errors`; both are for people. */
export function why(error: unknown, t: Words['t']): string {
    const response = (error as { response?: { data?: { message?: unknown } } } | null)?.response;
    // It may have arrived all the same, so nobody should just press again.
    if (response === undefined && (error as { isAxiosError?: boolean } | null)?.isAxiosError) return t('no_answer');
    const message = response?.data?.message;
    return typeof message === 'string' && message ? message : httpErrorToHuman(error);
}
