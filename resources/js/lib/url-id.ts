/**
 * A record id read from the page address, accepted only as a positive whole
 * number (as text, the way the screens used it before), otherwise null.
 *
 * Screens put these ids into REST paths. Unchecked, a crafted admin link could
 * carry `1?rest_route=…&_method=POST…` and steer the request (3.3.7 fix).
 */
export const positiveIntId = (
  value: string | null | undefined,
): string | null =>
  typeof value === "string" && /^[1-9]\d{0,17}$/.test(value) ? value : null;
