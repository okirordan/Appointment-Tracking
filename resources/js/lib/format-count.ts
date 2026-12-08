/**
 * KPI counters are shown zero-padded to three digits (6 → "006", 67 → "067")
 * so the figures line up. Anything that is not a whole, non-negative number
 * (percentages, labels, already formatted text) is returned unchanged.
 */
export function formatCount<T>(value: T): T | string {
    return typeof value === 'number' && Number.isInteger(value) && value >= 0 ? String(value).padStart(3, '0') : value;
}
