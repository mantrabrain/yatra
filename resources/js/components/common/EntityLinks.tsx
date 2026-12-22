/**
 * Links between related admin records (booking, customer, payments, travel
 * agency). Each one is plain text when there is nothing to link to or the
 * user may not open it.
 */
import React from "react";
import { usePermissions } from "../../hooks/usePermissions";
import { isModuleActive } from "../../lib/plugin-utils";

const LINK = "text-blue-600 dark:text-blue-400 hover:underline";

const query = (params: Record<string, string | number>) =>
  `?${new URLSearchParams(
    Object.entries({ page: "yatra", ...params }).map(([k, v]) => [k, String(v)]),
  ).toString()}`;

export const bookingUrl = (id: number) =>
  query({ subpage: "bookings", action: "view", id });
export const customerUrl = (id: number) =>
  query({ subpage: "customers", action: "view", id });
export const agencyUrl = (id: number) =>
  query({ subpage: "travel-agencies", agency: id });
export const paymentsUrl = (search: string) =>
  query({ subpage: "payments", search });
export const scheduledPaymentsUrl = (search: string) =>
  query({ subpage: "payments", tab: "scheduled", search });

interface LinkProps {
  id?: number | string | null;
  children: React.ReactNode;
  className?: string;
}

const entityLink = (
  url: (id: number) => string,
  allowed: (can: (cap: any) => boolean) => boolean,
): React.FC<LinkProps> =>
  function EntityLink({ id, children, className = "" }) {
    const { can } = usePermissions();
    const target = Number(id) || 0;
    if (target <= 0 || !allowed(can)) {
      return <span className={className}>{children}</span>;
    }
    return (
      <a href={url(target)} className={`${LINK} ${className}`}>
        {children}
      </a>
    );
  };

export const BookingLink = entityLink(bookingUrl, (can) =>
  can("yatra_view_bookings"),
);
export const CustomerLink = entityLink(customerUrl, (can) =>
  can("yatra_view_customers"),
);
export const AgencyLink = entityLink(
  agencyUrl,
  (can) => can("yatra_view_bookings") && isModuleActive("travel_agency"),
);

/** The `?search=` a link opened this list with. */
export const searchFromUrl = (): string =>
  new URLSearchParams(window.location.search).get("search") || "";
