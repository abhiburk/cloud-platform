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
