// Clocks and calendars. A moment is a number of seconds since 1970; a day is "2026-03-29". Everything between the two goes through a time zone,
// so 04:00 stays 04:00 when the clocks change, and a day can have 23 or 25 hours.

/** One way to write numbers and times in every language: 04:00, never 4 AM, and the digits the panel uses. */
const plain = (locale: string) => new Intl.Locale(locale, { numberingSystem: 'latn', hourCycle: 'h23', calendar: 'gregory' }).toString();

const kept = new Map<string, Intl.DateTimeFormat>();
const format = (locale: string, options: Intl.DateTimeFormatOptions) => {
    const key = locale + JSON.stringify(options);
    let one = kept.get(key);
    if (!one) kept.set(key, (one = new Intl.DateTimeFormat(plain(locale), { ...options, ...(options.hour ? { hourCycle: 'h23' } : {}) })));
    return one;
};

/** "2026-03-29T04:00" on the wall of a zone. */
export function wall(at: number, zone: string): string {
    const parts = Object.fromEntries(format('en', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(at * 1000).map(({ type, value }) => [type, value]));
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

const flat = (text: string) => Date.parse(`${text.length === 10 ? `${text}T00:00` : text}:00Z`) / 1000;

/** The moment of a time on the wall. One the clocks leave out is as far after midnight as it says; of one that comes twice it is the first. */
export function moment(text: string, zone: string): number {
    const want = flat(text);
    const offsets = [want - 86_400, want + 86_400].map((at) => flat(wall(at, zone)) - Math.floor(at / 60) * 60);
    const fits = offsets.map((offset) => want - offset).filter((at) => wall(at, zone) === wall(want, 'UTC'));
    return fits.length ? Math.min(...fits) : want - offsets[0]!;
}

export const dayOf = (at: number, zone: string) => wall(at, zone).slice(0, 10);
export const clockOf = (at: number, zone: string) => wall(at, zone).slice(11);
export const minuteOf = (at: number, zone: string) => Number(clockOf(at, zone).slice(0, 2)) * 60 + Number(clockOf(at, zone).slice(3));
export const shift = (day: string, by: number) => new Date(Date.parse(`${day}T00:00Z`) + by * 86_400_000).toISOString().slice(0, 10);
export const months = (day: string, by: number) => new Date(Date.UTC(Number(day.slice(0, 4)), Number(day.slice(5, 7)) - 1 + by, 1)).toISOString().slice(0, 10);
/** Sunday is 0. */
export const weekdayOf = (day: string) => new Date(`${day}T00:00Z`).getUTCDay();

/** The day a week begins with for the reader, Sunday 0. */
export function weekBegins(locale: string): number {
    const known = new Intl.Locale(locale) as Intl.Locale & { getWeekInfo?: () => { firstDay: number }; weekInfo?: { firstDay: number } };
    return ((known.getWeekInfo?.() ?? known.weekInfo)?.firstDay ?? 1) % 7;
}
export const weekOf = (day: string, locale: string) => shift(day, -((weekdayOf(day) - weekBegins(locale) + 7) % 7));

export const here = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
export const zones = (chosen: string): string[] => {
    const all = ['UTC', ...Intl.supportedValuesOf('timeZone')];
    return all.includes(chosen) || !chosen ? all : [chosen, ...all];
};

export const saysDay = (day: string, locale: string, options: Intl.DateTimeFormatOptions = { weekday: 'long', day: 'numeric', month: 'long' }) => format(locale, { ...options, timeZone: 'UTC' }).format(new Date(`${day}T00:00Z`));
/** "04:00" as it is written everywhere. */
export const clock = (at: number, zone: string) => clockOf(at, zone);
export const exactly = (at: number, locale: string, zone: string) => format(locale, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: zone }).format(at * 1000);
export const weekday = (day: number, locale: string, form: 'long' | 'short' = 'long') => format(locale, { weekday: form, timeZone: 'UTC' }).format(Date.UTC(2026, 0, 4 + day));
export const list = (all: string[], locale: string) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(all);

const steps: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31_536_000], ['month', 2_592_000], ['day', 86_400], ['hour', 3600], ['minute', 60]];
export function ago(at: number, locale: string): string {
    const seconds = at - Date.now() / 1000;
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 1];
    return new Intl.RelativeTimeFormat(plain(locale), { numeric: 'auto' }).format(Math.round(seconds / size), unit);
}

const unit = (value: number, name: string, locale: string, unitDisplay: 'long' | 'short') => new Intl.NumberFormat(plain(locale), { style: 'unit', unit: name, unitDisplay }).format(value);
/** "90 minutes", "2 hours": the largest unit that needs no fraction, with the right plural in every language. */
export function span(seconds: number, locale: string, form: 'long' | 'short' = 'long'): string {
    const [name, size] = ([['day', 86_400], ['hour', 3600], ['minute', 60]] as const).find(([, size]) => seconds >= size && seconds % size === 0) ?? (['second', 1] as const);
    return unit(seconds / size, name, locale, form);
}
/** How long something took: "1 min 20 sec". */
export function lasted(seconds: number, locale: string): string {
    const part = (value: number, name: string) => unit(value, name, locale, 'short');
    if (seconds < 60) return part(Math.max(0, Math.round(seconds)), 'second');
    const minutes = Math.floor(seconds / 60);
    return minutes < 60 ? `${part(minutes, 'minute')} ${part(Math.round(seconds % 60), 'second')}` : `${part(Math.floor(minutes / 60), 'hour')} ${part(minutes % 60, 'minute')}`;
}

/** A name from outside stands in a sentence without turning its direction. */
export const apart = (name: string) => `\u2068${name}\u2069`;

/** Things one after the other, with the comma of the language. */
export const row = (all: string[], locale: string): string => all.join(locale.startsWith('ar') ? '، ' : locale.startsWith('zh') ? '、' : ', ');
