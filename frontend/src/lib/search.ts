/** True when every word of the query appears in one of the fields (case-insensitive): "web mum" finds web-01 in Mumbai. */
export function matches(query: string, ...fields: (string | number | null | undefined)[]): boolean {
  const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean)
  if (!words.length) return true
  const text = fields.filter((f) => f !== null && f !== undefined).join(' ').toLowerCase()
  return words.every((w) => text.includes(w))
}
