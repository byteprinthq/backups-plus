export type Texts = { [key: string]: string | Texts };
export type Values = Record<string, string | number>;

const find = (texts: Texts | undefined, key: string): string | undefined => {
    const found = key.split('.').reduce<string | Texts | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), texts);
    return typeof found === 'string' ? found : undefined;
};

/** A text with its values, in the form its number needs: "days_few" where the language has one, else "days". */
export function fill(all: (Texts | undefined)[], key: string, values: Values = {}, locale = 'en'): string {
    const form = typeof values.count === 'number' ? `${key}_${new Intl.PluralRules(locale).select(values.count)}` : key;
    const text = all.map((texts) => find(texts, form) ?? find(texts, key)).find((one) => one !== undefined) ?? key;
    return text.replace(/\{\{([\w.-]+)\}\}/g, (whole, name: string) => String(values[name] ?? whole));
}

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago", "in 2 days". Below a minute it says one minute: "Last good backup now" is no sentence. */
export function ago(date: string, locale: string, now = Date.now()): string {
    const seconds = (new Date(date).getTime() - now) / 1000;
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['minute', 60];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(Math.trunc(seconds / size) || (seconds > 0 ? 1 : -1), unit);
}

/** "Today, 14:02", "Mon, 21 Dec, 04:00": the day in words as long as people think in it. */
/** `begins`: it stands alone or first, so it has a capital. Inside a sentence it has none. */
export function day(date: string, locale: string, begins = false, now = new Date()): string {
    const at = new Date(date);
    const time = new Intl.DateTimeFormat(locale, { timeStyle: 'short' }).format(at);
    const start = (one: Date) => new Date(one.getFullYear(), one.getMonth(), one.getDate()).getTime();
    const days = Math.round((start(at) - start(now)) / 86_400_000);
    if (Math.abs(days) <= 1) {
        const word = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(days, 'day');
        return `${begins ? word.charAt(0).toLocaleUpperCase(locale) + word.slice(1) : word}, ${time}`;
    }
    return new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short', ...(at.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }), hour: 'numeric', minute: '2-digit' }).format(at);
}

const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'];

/** "26 bytes", "1.2 MB", with unit and number as the language writes them. */
export function bytes(size: number, locale: string): string {
    const step = size < 1 ? 0 : Math.min(units.length - 1, Math.floor(Math.log(size) / Math.log(1024)));
    const value = size / 1024 ** step;
    return new Intl.NumberFormat(locale, { style: 'unit', unit: units[step], unitDisplay: step === 0 ? 'long' : 'short', maximumFractionDigits: step === 0 || value >= 100 ? 0 : 1 }).format(value);
}

export const percent = (value: number, locale: string): string => new Intl.NumberFormat(locale, { style: 'percent' }).format(value / 100);
