import { endOfMonth, format, isValid, parse, startOfMonth, subDays, subMonths } from 'date-fns';
import { CLINIC_TIME_ZONE, CURRENCY, LOCALE } from '../config';

const moneyFormatter = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: CURRENCY });
const numberFormatter = new Intl.NumberFormat(LOCALE);

export function formatMoney(value: number): string {
  return moneyFormatter.format(value);
}

export function formatNumber(value: number): string {
  return numberFormatter.format(value);
}

/**
 * "2026-12-02 09:30:00" (clinic local time from the API) -> "2 Dec 2026, 09:30".
 * parse() + format() both use wall-clock values, so the device timezone does not shift the hour.
 */
export function formatClinicDateTime(value: string | null): string {
  if (!value) return '—';
  const date = parse(value, 'yyyy-MM-dd HH:mm:ss', new Date());
  return isValid(date) ? format(date, 'd MMM yyyy, HH:mm') : value;
}

/** "1990-04-21" -> "21 Apr 1990". */
export function formatDate(value: string | null): string {
  if (!value) return '—';
  const date = parse(value, 'yyyy-MM-dd', new Date());
  return isValid(date) ? format(date, 'd MMM yyyy') : value;
}

/** Current clinic wall-clock time as "YYYY-MM-DD HH:MM:SS" (same format as the API). */
export function clinicNow(): string {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: CLINIC_TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date());
  const get = (type: Intl.DateTimeFormatPartTypes): string => parts.find((p) => p.type === type)?.value ?? '00';
  return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')}:${get('second')}`;
}

/** Today's clinic date "YYYY-MM-DD". */
export function clinicToday(): string {
  return clinicNow().slice(0, 10);
}

/** First day of the current clinic month "YYYY-MM-01". */
export function clinicMonthStart(): string {
  return `${clinicToday().slice(0, 7)}-01`;
}

/** "no_show" -> "no show", "follow_up" -> "follow up". */
export function labelize(value: string): string {
  return value.replace(/_/g, ' ');
}

/** "Demo User" -> "DU". */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => word[0]?.toUpperCase() ?? '')
    .join('');
}

/** Clinic date N days before today, "YYYY-MM-DD". */
export function clinicDaysAgo(days: number): string {
  return format(subDays(parse(clinicToday(), 'yyyy-MM-dd', new Date()), days), 'yyyy-MM-dd');
}

/** First and last day of the previous clinic month. */
export function clinicPreviousMonth(): { from: string; to: string } {
  const previous = subMonths(parse(clinicToday(), 'yyyy-MM-dd', new Date()), 1);
  return { from: format(startOfMonth(previous), 'yyyy-MM-dd'), to: format(endOfMonth(previous), 'yyyy-MM-dd') };
}

/** "2026-12-02" -> "2 Dec" (chart axis labels). */
export function formatShortDate(value: string): string {
  const date = parse(value, 'yyyy-MM-dd', new Date());
  return isValid(date) ? format(date, 'd MMM') : value;
}

/** Compact money for chart axes: 1250 -> "$1.3K". */
export function formatMoneyCompact(value: number): string {
  return new Intl.NumberFormat(LOCALE, { style: 'currency', currency: CURRENCY, notation: 'compact', maximumFractionDigits: 1 }).format(value);
}

/** Percentage change, or null when the previous value is 0. */
export function percentChange(current: number, previous: number): number | null {
  return previous === 0 ? null : ((current - previous) / previous) * 100;
}
