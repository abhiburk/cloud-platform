/**
 * Adds decimal amounts exactly (as integers of their smallest shown unit), never as floats: "0.1" + "0.2" is "0.30".
 * The result keeps the most decimals any amount has, and at least two.
 */
export function addAmounts(amounts: string[]): string {
  const places = Math.max(2, ...amounts.map((a) => (a.split('.')[1] ?? '').length))
  const scaled = amounts.reduce((sum, a) => {
    const negative = a.startsWith('-')
    const [whole, fraction = ''] = (negative ? a.slice(1) : a).split('.')
    const units = BigInt(`${whole || '0'}${fraction.padEnd(places, '0')}`)
    return sum + (negative ? -units : units)
  }, 0n)
  const negative = scaled < 0n
  const digits = (negative ? -scaled : scaled).toString().padStart(places + 1, '0')
  return `${negative ? '-' : ''}${digits.slice(0, -places)}.${digits.slice(-places)}`
}

/**
 * Multiplies a decimal amount by a whole quantity exactly (never as floats): "0.022" × 5 is "0.110"; "0.1" × 3 is
 * "0.30". The result keeps the amount's decimals, and at least two.
 */
export function multiplyAmount(amount: string, quantity: number): string {
  const places = Math.max(2, (amount.split('.')[1] ?? '').length)
  const negative = amount.startsWith('-') !== quantity < 0
  const [whole, fraction = ''] = amount.replace('-', '').split('.')
  const scaled = BigInt(`${whole || '0'}${fraction.padEnd(places, '0')}`) * BigInt(Math.abs(Math.trunc(quantity)))
  const digits = scaled.toString().padStart(places + 1, '0')
  return `${negative && scaled !== 0n ? '-' : ''}${digits.slice(0, -places)}.${digits.slice(-places)}`
}

/** In the currency's hundredths (paise), for display maths. */
export const paise = (value: string | null | undefined): bigint => {
  const [whole = '0', frac = ''] = (value ?? '0').replace('-', '').split('.')
  const v = BigInt(whole || '0') * 100n + BigInt((frac + '00').slice(0, 2))
  return (value ?? '').startsWith('-') ? -v : v
}
/** Back to "1234.56". */
export const fromPaise = (p: bigint): string => {
  const a = p < 0n ? -p : p
  return `${p < 0n ? '-' : ''}${a / 100n}.${String(a % 100n).padStart(2, '0')}`
}
/** How many whole days `balance` lasts at `daily` a day (null when nothing is spent). */
export const daysAt = (balance: string, daily: string | null | undefined): number | null => {
  const d = paise(daily)
  return d > 0n ? Number(paise(balance) / d) : null
}
/** `part` as a whole percent of `whole` (null when the whole is nothing). */
export const percentOf = (part: string | null | undefined, whole: string | null | undefined): number | null => {
  const w = paise(whole)
  return w > 0n ? Number((paise(part) * 100n) / w) : null
}
