/**
 * "Customer requests waiting for a reply" — on the Dashboard and the Bookings
 * list, so a change or cancellation request is seen without opening every
 * booking. Lists the open requests (GET /bookings/customer-requests); renders
 * nothing when there are none or the server predates the endpoint.
 */
import React, { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Inbox } from "lucide-react";
import { __, _n, sprintf } from "../../lib/i18n";
import { apiClient } from "../../lib/api-client";

export const CUSTOMER_REQUESTS_QUERY_KEY = ["yatra", "customer-requests"] as const;

interface OpenRequest {
  booking_id: number;
  reference: string;
  customer: string;
  travel_date: string;
  request_id: string;
  type: "cancel" | "change";
  type_label: string;
  message: string;
  created_at: string;
}

const SHOWN = 5;

export const CustomerRequestsNotice: React.FC = () => {
  const [all, setAll] = useState(false);
  const { data } = useQuery({
    queryKey: CUSTOMER_REQUESTS_QUERY_KEY,
    queryFn: async () => {
      const res: any = await apiClient.get("/bookings/customer-requests");
      return {
        items: (Array.isArray(res?.data) ? res.data : []) as OpenRequest[],
        total: Number(res?.total) || 0,
      };
    },
    staleTime: 30_000,
    refetchInterval: 60_000,
    retry: false,
  });

  const items = data?.items || [];
  if (items.length === 0) return null;
  const total = Math.max(data?.total || 0, items.length);
  const shown = all ? items : items.slice(0, SHOWN);
  const base = `${window.yatraAdmin?.siteUrl || ""}/wp-admin/admin.php?page=yatra&subpage=bookings&action=view&id=`;

  return (
    <div
      className="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-800/60 dark:bg-amber-900/20"
      data-testid="customer-requests-notice"
    >
      <div className="mb-2 flex items-center gap-2 text-sm font-semibold text-amber-900 dark:text-amber-200">
        <Inbox className="h-4 w-4" />
        {sprintf(
          _n(
            "%d customer request is waiting for a reply",
            "%d customer requests are waiting for a reply",
            total,
            "yatra",
          ),
          total,
        )}
      </div>
      <ul className="m-0 list-none space-y-1.5 p-0">
        {shown.map((r) => (
          <li
            key={r.request_id}
            className="m-0 flex flex-wrap items-baseline gap-x-2 text-sm text-gray-700 dark:text-gray-300"
          >
            <span
              className={`rounded-full px-2 py-0.5 text-xs font-medium ${
                r.type === "cancel"
                  ? "bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300"
                  : "bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300"
              }`}
            >
              {r.type_label}
            </span>
            <a
              href={`${base}${r.booking_id}`}
              className="font-medium text-blue-700 hover:underline dark:text-blue-300"
              data-testid={`customer-request-link-${r.booking_id}`}
            >
              {r.reference || `#${r.booking_id}`}
            </a>
            {r.customer && <span>{r.customer}</span>}
            <span className="min-w-0 flex-1 truncate text-gray-500 dark:text-gray-400" title={r.message}>
              “{r.message}”
            </span>
          </li>
        ))}
      </ul>
      {items.length > SHOWN && (
        <button
          type="button"
          onClick={() => setAll(!all)}
          className="mt-2 text-xs font-medium text-amber-900 underline dark:text-amber-200"
        >
          {all ? __("Show fewer", "yatra") : __("Show all", "yatra")}
        </button>
      )}
    </div>
  );
};

export default CustomerRequestsNotice;
