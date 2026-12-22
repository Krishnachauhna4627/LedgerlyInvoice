// A record id from the URL: a positive whole number, or null when it is anything else ("abc", "0", "1.5", "-2").
// Pages with an :id route show "not found" for null instead of treating the URL as a new record.
export function parseRouteId(value: string | null): number | null {
  return value !== null && /^[1-9]\d{0,15}$/.test(value) ? Number(value) : null;
}
