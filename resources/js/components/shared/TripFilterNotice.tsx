/**
 * "Showing only <trip>" bar for lists opened from a trip (Trips → View
 * bookings / View payments). The trip comes from the URL (`trip_id`), so it is
 * never remembered between visits like the other list filters.
 *
 * @package Yatra
 */

import React from "react";
import { X } from "lucide-react";
import { __, sprintf } from "../../lib/i18n";

/** The trip id the list was opened for (from `?trip_id=`), or 0. */
export function tripIdFromUrl(): number {
  if (typeof window === "undefined") {
    return 0;
  }
  const id = parseInt(
    new URLSearchParams(window.location.search).get("trip_id") || "",
    10,
  );
  return Number.isFinite(id) && id > 0 ? id : 0;
}

/** Drop `trip_id` from the address bar without reloading the screen. */
export function clearTripIdFromUrl(): void {
  if (typeof window === "undefined") {
    return;
  }
  const params = new URLSearchParams(window.location.search);
  if (!params.has("trip_id")) {
    return;
  }
  params.delete("trip_id");
  window.history.replaceState(
    window.history.state,
    "",
    `${window.location.pathname}?${params.toString()}`,
  );
}

interface TripFilterNoticeProps {
  tripId: number;
  tripTitle?: string;
  onClear: () => void;
}

export const TripFilterNotice: React.FC<TripFilterNoticeProps> = ({
  tripId,
  tripTitle,
  onClear,
}) => {
  if (!tripId) {
    return null;
  }
  const label = tripTitle
    ? tripTitle
    : /* translators: %d: trip ID. */
      sprintf(__("Trip #%d", "yatra"), tripId);

  return (
    <div className="flex items-center justify-between gap-3 rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-900/20 px-4 py-2 text-sm text-blue-800 dark:text-blue-300">
      <span>
        {sprintf(
          /* translators: %s: trip name. */
          __("Showing only: %s", "yatra"),
          label,
        )}
      </span>
      <button
        type="button"
        onClick={onClear}
        className="inline-flex items-center gap-1 font-medium hover:underline"
      >
        <X className="w-3.5 h-3.5" />
        {__("Show all", "yatra")}
      </button>
    </div>
  );
};
