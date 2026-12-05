import { useAuth } from '@/stores/auth'

/**
 * Every date in the portal, in the signed-in user's time zone (profile), or the browser's when they haven't chosen
 * one. The API is always UTC. Billing dates use the billing account's time zone instead (see `billingDate`).
 */
export const browserTimeZone = (): string => Intl.DateTimeFormat().resolvedOptions().timeZone

export function userTimeZone(): string {
  try {
    return useAuth().user?.timezone || browserTimeZone()
  } catch {
    return browserTimeZone()   // outside the app (tests)
  }
}

const format = (iso: string | Date, options: Intl.DateTimeFormatOptions, timeZone = userTimeZone()) =>
  new Intl.DateTimeFormat(undefined, { timeZone, ...options }).format(typeof iso === 'string' ? new Date(iso) : iso)

/** "just now", "5 min ago", "3 h ago", "yesterday", then the date */
/** How long ago, at any age: "3 days ago", "3 months ago", "1 year ago" (lists' "Created" column). */
export function sinceText(iso: string | null | undefined): string {
  if (!iso) return ''
  const seconds = (Date.now() - new Date(iso).getTime()) / 1000
  if (seconds < 60) return 'just now'
  // The largest unit the age reaches: 3 months, not 13 weeks.
  const units: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31557600], ['month', 2629800], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]]
  const [unit, size] = units.find(([, s]) => seconds >= s)!
  return new Intl.RelativeTimeFormat('en', { numeric: 'auto' }).format(-Math.floor(seconds / size), unit)
}

export function agoText(iso: string): string {
  const seconds = (Date.now() - new Date(iso).getTime()) / 1000
  const rtf = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto', style: 'short' })
  if (seconds < 60) return 'just now'
  if (seconds < 3600) return rtf.format(-Math.floor(seconds / 60), 'minute')
  if (seconds < 86400) return rtf.format(-Math.floor(seconds / 3600), 'hour')
  if (seconds < 172800) return rtf.format(-1, 'day')
  return format(iso, { day: 'numeric', month: 'short' })
}
/** 17:42 */
export const timeText = (iso: string) => format(iso, { hour: '2-digit', minute: '2-digit' })
/** 1 Dec */
export const dayText = (iso: string) => format(iso, { day: 'numeric', month: 'short' })
/** 1 Dec 2026 */
export const dateText = (iso: string | null | undefined) => (iso ? format(iso, { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
/** 1 Dec, 17:42 */
export const dateTimeShort = (iso: string | null | undefined) => (iso ? format(iso, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—')
/** 1 Dec 2026, 17:42 */
export const dateTimeText = (iso: string | null | undefined) => (iso ? format(iso, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—')
/** Tuesday, 1 December (today, for greetings) */
export const todayText = () => format(new Date(), { weekday: 'long', day: 'numeric', month: 'long' })
/** The hour now in the user's time zone (0–23). */
export const hourNow = () => Number(format(new Date(), { hour: 'numeric', hourCycle: 'h23' }))

/**
 * A billing date: a calendar date (`2026-12-01`, never shifted) or an instant shown in the billing account's time
 * zone — as on the invoice PDF.
 */
export function billingDate(value: string | null | undefined, timeZone: string): string {
  if (!value) return '—'
  return /^\d{4}-\d{2}-\d{2}$/.test(value)
    ? format(`${value}T12:00:00Z`, { day: 'numeric', month: 'short', year: 'numeric' }, 'UTC')
    : format(value, { day: 'numeric', month: 'short', year: 'numeric' }, timeZone)
}

/** "1 Nov – 30 Nov 2026": a billing period (its end is exclusive) in the billing account's time zone. */
export function periodText(p: { start: string; end: string; start_date?: string; end_date?: string } | null, timeZone = 'UTC'): string {
  if (!p) return '—'
  // CloudBill's dates when given (CloudBill ADR-0066: the account's time zone, ending as the billing setting says).
  if (p.start_date && p.end_date) {
    const day = (d: string) => new Date(`${d}T12:00:00Z`)
    return `${format(day(p.start_date), { day: 'numeric', month: 'short', year: p.start_date.slice(0, 4) === p.end_date.slice(0, 4) ? undefined : 'numeric' }, 'UTC')} – ${format(day(p.end_date), { day: 'numeric', month: 'short', year: 'numeric' }, 'UTC')}`
  }
  const end = new Date(new Date(p.end).getTime() - 1)
  return `${format(p.start, { day: 'numeric', month: 'short' }, timeZone)} – ${format(end, { day: 'numeric', month: 'short', year: 'numeric' }, timeZone)}`
}

/** Every IANA time zone the browser knows, for the profile picker. */
export const timeZones = (): string[] => (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf?.('timeZone') ?? [browserTimeZone()]

/**
 * Days past a due date (YYYY-MM-DD), counted in the account's time zone as CloudBill does: overdue once the due date
 * has ended there, so the day after it is 1. Zero while not yet overdue.
 */
export function daysOverdue(dueDate: string | null | undefined, timeZone: string, now: Date = new Date()): number {
  if (!dueDate) return 0
  const today = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now)
  const days = Math.round((Date.parse(`${today}T00:00:00Z`) - Date.parse(`${dueDate}T00:00:00Z`)) / 86_400_000)
  return Math.max(0, days)
}
