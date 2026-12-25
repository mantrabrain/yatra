/**
 * Departure-day check-in list (3.3.5).
 *
 * One row per booking on the departure: lead name, phone, travellers, what
 * is still owed, and a Check in / Undo button. Built for a phone at the
 * meeting point: rows stack, the button is large, and the filter finds a
 * name or reference quickly.
 */
import React, { useMemo, useState } from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { __, _n, sprintf } from "../../lib/i18n";
import { usePermissions } from "../../hooks/usePermissions";
import { apiClient } from "../../lib/api-client";
import { formatYatraMoney } from "../../lib/currency-display";
import { formatDate } from "../../lib/dateFormat";

export interface DepartureBookingRow {
  id: number;
  reference: string;
  name: string;
  phone: string;
  travelers_count: number;
  status: string;
  payment_status: string;
  amount_due: number;
  currency: string;
  checked_in: { at: string; by: number; by_name: string } | null;
}

interface Props {
  bookings: DepartureBookingRow[];
  queryKey: unknown[];
}

// The stored time is site time ("Y-m-d H:i:s"): show it as is, never through a
// timezone conversion.
const checkedInWhen = (at: string) =>
  `${formatDate(at.slice(0, 10))} ${at.slice(11, 16)}`.trim();

const CHECKABLE = ["confirmed", "completed", "pending", "processing", "on_hold"];

const DepartureCheckInList: React.FC<Props> = ({ bookings, queryKey }) => {
  const qc = useQueryClient();
  // Checking in needs the change-status capability (Front Desk has it);
  // viewers of the departure without it see the list but no buttons.
  const { can } = usePermissions();
  const mayCheckIn = can("yatra_change_booking_status");
  const [filter, setFilter] = useState("");
  const [messages, setMessages] = useState<Record<number, { ok: boolean; text: string; canForce?: boolean }>>({});

  const mutation = useMutation({
    mutationFn: async (vars: { id: number; checkedIn: boolean; force?: boolean }) =>
      apiClient.put(`/bookings/${vars.id}/check-in`, {
        checked_in: vars.checkedIn,
        force: Boolean(vars.force),
      }),
    onSuccess: (res: any, vars) => {
      setMessages((m) => ({ ...m, [vars.id]: { ok: true, text: res?.message || "" } }));
      qc.invalidateQueries({ queryKey });
    },
    onError: (err: any, vars) => {
      const data = err?.response?.data || {};
      setMessages((m) => ({
        ...m,
        [vars.id]: {
          ok: false,
          text: data.message || err?.message || __("Something went wrong.", "yatra"),
          canForce: data.code === "blocked",
        },
      }));
    },
  });

  const active = bookings.filter((b) => CHECKABLE.includes(b.status));
  const people = active.reduce((n, b) => n + (Number(b.travelers_count) || 0), 0);
  const arrived = active
    .filter((b) => b.checked_in)
    .reduce((n, b) => n + (Number(b.travelers_count) || 0), 0);

  const shown = useMemo(() => {
    const q = filter.trim().toLowerCase();
    if (!q) return bookings;
    return bookings.filter(
      (b) =>
        b.name.toLowerCase().includes(q) ||
        b.reference.toLowerCase().includes(q) ||
        b.phone.replace(/\s+/g, "").includes(q.replace(/\s+/g, "")),
    );
  }, [bookings, filter]);

  return (
    <div className="space-y-3" data-testid="departure-checkin">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
        <p className="text-sm font-medium text-gray-900 dark:text-white" data-testid="checkin-count">
          {sprintf(
            // translators: 1: travellers checked in, 2: travellers booked.
            _n("%1$d of %2$d traveller checked in", "%1$d of %2$d travellers checked in", people, "yatra"),
            arrived,
            people,
          )}
        </p>
        <input
          type="search"
          value={filter}
          onChange={(e) => setFilter(e.target.value)}
          placeholder={__("Find name, reference or phone", "yatra")}
          aria-label={__("Find name, reference or phone", "yatra")}
          className="w-full sm:w-64 rounded-md border border-gray-300 dark:border-gray-600 dark:bg-gray-800 px-3 py-2 text-sm"
        />
      </div>

      {shown.map((b) => {
        const checkable = CHECKABLE.includes(b.status);
        const msg = messages[b.id];
        const busy = mutation.isPending && mutation.variables?.id === b.id;
        return (
          <div
            key={b.id}
            className={`rounded-lg border p-3 sm:p-4 ${
              b.checked_in
                ? "border-green-300 bg-green-50 dark:bg-green-900/20 dark:border-green-800"
                : "border-gray-200 bg-gray-50 dark:bg-gray-800 dark:border-gray-700"
            }`}
            data-testid="checkin-row"
            data-booking-id={b.id}
          >
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
              <div className="min-w-0">
                <p className="font-medium text-gray-900 dark:text-white truncate">
                  {b.name || __("(no name)", "yatra")}{" "}
                  <span className="text-gray-500 font-normal">
                    ·{" "}
                    {sprintf(
                      // translators: %d: number of travellers.
                      _n("%d traveller", "%d travellers", Number(b.travelers_count) || 0, "yatra"),
                      Number(b.travelers_count) || 0,
                    )}
                  </span>
                </p>
                <p className="text-xs text-gray-600 dark:text-gray-400 mt-0.5">
                  <a
                    href={`?page=yatra&subpage=bookings&action=view&id=${b.id}`}
                    className="text-blue-600 hover:underline"
                  >
                    {b.reference || `#${b.id}`}
                  </a>
                  {b.phone && (
                    <>
                      {" · "}
                      <a href={`tel:${b.phone.replace(/[^\d+]/g, "")}`} className="hover:underline">
                        {b.phone}
                      </a>
                    </>
                  )}
                  {!checkable && <> · {b.status}</>}
                </p>
                {Number(b.amount_due) > 0 && checkable && (
                  <p className="text-xs font-medium text-orange-600 dark:text-orange-400 mt-0.5" data-testid="checkin-due">
                    {sprintf(
                      // translators: %s: amount still owed.
                      __("Still to pay: %s", "yatra"),
                      formatYatraMoney(Number(b.amount_due) || 0, b.currency || (window as any)?.yatraAdmin?.currency || "USD", {
                        zeroAsUnknown: false,
                      }),
                    )}
                  </p>
                )}
                {b.checked_in && (
                  <p className="text-xs text-green-700 dark:text-green-400 mt-0.5">
                    {b.checked_in.by_name
                      ? sprintf(
                          // translators: 1: date and time, 2: staff name.
                          __("Checked in %1$s by %2$s", "yatra"),
                          checkedInWhen(b.checked_in.at),
                          b.checked_in.by_name,
                        )
                      : sprintf(
                          // translators: %s: date and time.
                          __("Checked in %s", "yatra"),
                          checkedInWhen(b.checked_in.at),
                        )}
                  </p>
                )}
                {msg && !msg.ok && (
                  <p className="text-xs text-red-600 mt-1" role="alert">
                    {msg.text}
                  </p>
                )}
              </div>
              {checkable && mayCheckIn && (
                <div className="flex gap-2 shrink-0">
                  {b.checked_in ? (
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() => mutation.mutate({ id: b.id, checkedIn: false })}
                      className="px-3 py-2 rounded-md border border-gray-300 text-sm text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50"
                      data-testid="checkin-undo"
                    >
                      {__("Undo", "yatra")}
                    </button>
                  ) : (
                    <>
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() => mutation.mutate({ id: b.id, checkedIn: true })}
                        className="px-4 py-2 rounded-md bg-green-600 text-white text-sm font-medium hover:bg-green-700 disabled:opacity-50 min-w-[110px]"
                        data-testid="checkin-button"
                      >
                        {busy ? __("Saving…", "yatra") : __("Check in", "yatra")}
                      </button>
                      {msg?.canForce && (
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => mutation.mutate({ id: b.id, checkedIn: true, force: true })}
                          className="px-3 py-2 rounded-md border border-orange-400 text-orange-700 text-sm hover:bg-orange-50 disabled:opacity-50"
                          data-testid="checkin-force"
                        >
                          {__("Check in anyway", "yatra")}
                        </button>
                      )}
                    </>
                  )}
                </div>
              )}
            </div>
          </div>
        );
      })}
      {shown.length === 0 && (
        <p className="text-sm text-gray-500">{__("No booking matches.", "yatra")}</p>
      )}
    </div>
  );
};

export default DepartureCheckInList;
