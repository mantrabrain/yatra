/**
 * The Gateway Title for a stored payment method ("agency_invoice" → "Pay on
 * invoice"), as set in Settings → Payments, so every admin screen names a
 * method the same way. Anything that isn't a gateway is returned as stored.
 */
export const paymentMethodLabel = (
  method?: string | null,
  fallback?: string,
): string => {
  const raw = String(method ?? "").trim();
  if (!raw) return fallback ?? "";
  const labels = (window as any)?.yatraAdmin?.paymentMethodLabels ?? {};
  const key = raw.toLowerCase().replace(/[\s.-]+/g, "_");
  return labels[raw] || labels[key] || fallback || raw;
};
