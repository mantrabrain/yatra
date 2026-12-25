import React from "react";
import {
  Calendar,
  CreditCard,
  User,
  LifeBuoy,
  FileText,
  Package,
  MapPin,
  ChevronRight,
  ArrowRight,
  Sparkles,
  Plane,
  Clock,
  CheckCircle2,
  AlertCircle,
  Bell,
} from "lucide-react";
import { __, _n, sprintf } from "../../lib/i18n";
import {
  formatDate,
  formatTravelDateRange,
  getBadge,
  getStatusLabel,
  currency,
  isUpcomingBooking,
  phoneToTelHref,
} from "./utils";
import type { Booking, Payment, CustomerProfile } from "./types";
import { apiClient } from "../../lib/api-client";
import { API_ENDPOINTS } from "../../lib/api-endpoints";

/**
 * Bookings the customer can pay a balance on now (same rule as the
 * "Pay balance" button on the Bookings page), soonest trip first.
 */
const canPayOnline = (): boolean =>
  !["", "0", "no", false].includes((window as any).yatraAccountPage?.canPayOnline); // wp_localize_script turns false into ""

const payableBookings = (bookings: Booking[]): Booking[] => {
  return bookings
    .filter((b: any) => {
      const due = Number(b.amount_due ?? (Number(b.total_amount) || 0) - (Number(b.amount_paid) || 0)) || 0;
      const status = String(b.booking_status || b.status || "");
      return due > 0.009 && b.payment_status !== "paid" && !["cancelled", "refunded", "failed", "waitlist"].includes(status);
    })
    .sort((a: any, b: any) => String(a.travel_date || "9999").localeCompare(String(b.travel_date || "9999")));
};

/** "You owe $X on <trip> — Pay now" at the top of My Account (3.3.5). */
const BalanceDueBanner: React.FC<{ bookings: Booking[]; onSectionChange: (s: string) => void }> = ({ bookings, onSectionChange }) => {
  const [loading, setLoading] = React.useState(false);
  const owing = payableBookings(bookings);
  if (!owing.length) return null;
  const first: any = owing[0];
  const due = Number(first.amount_due ?? (Number(first.total_amount) || 0) - (Number(first.amount_paid) || 0)) || 0;
  const pay = async () => {
    setLoading(true);
    try {
      const response: any = await apiClient.post(API_ENDPOINTS.PAYMENT_REMAINING_SESSION, { booking_id: Number(first.id) });
      const payload = response && typeof response === "object" && response.data && typeof response.data === "object" ? response.data : response;
      const url = payload && typeof payload.checkout_url === "string" ? payload.checkout_url : "";
      if (url) {
        window.location.href = url;
        return;
      }
      window.alert(__("Could not start payment. Please try again.", "yatra"));
    } catch (error) {
      window.alert(error instanceof Error && error.message ? error.message : __("Could not start payment.", "yatra"));
    }
    setLoading(false);
  };
  return (
    <div
      className="yatra-balance-due-banner flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between rounded-xl border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 p-4"
      role="status"
    >
      <div className="flex items-start gap-3">
        <AlertCircle className="w-5 h-5 mt-0.5 text-amber-600 dark:text-amber-400 shrink-0" />
        <div>
          <p className="font-semibold text-gray-900 dark:text-white">
            {sprintf(
              // translators: 1: amount owed, 2: trip name.
              __("Balance due: %1$s for %2$s", "yatra"),
              currency(due, first.currency),
              first.trip_title || first.trip_name || "",
            )}
          </p>
          <p className="text-sm text-gray-600 dark:text-gray-300">
            {first.travel_date ? sprintf(
              // translators: %s: travel date.
              __("Trip date: %s", "yatra"),
              formatDate(first.travel_date),
            ) : null}
            {owing.length > 1 ? " · " + sprintf(
              // translators: %d: number of other bookings with a balance.
              _n("%d more booking with a balance", "%d more bookings with a balance", owing.length - 1, "yatra"),
              owing.length - 1,
            ) : null}
          </p>
        </div>
      </div>
      <div className="flex gap-2 shrink-0">
        {owing.length > 1 && (
          <button
            type="button"
            onClick={() => onSectionChange("bookings")}
            className="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-medium text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-800"
          >
            {__("View all", "yatra")}
          </button>
        )}
        {canPayOnline() ? (
          <button
            type="button"
            onClick={pay}
            disabled={loading}
            className="yatra-balance-pay-now px-4 py-2 rounded-lg bg-emerald-600 text-white hover:bg-emerald-700 text-sm font-semibold disabled:opacity-50"
          >
            {loading ? __("Opening…", "yatra") : __("Pay now", "yatra")}
          </button>
        ) : (
          // No online payment method: the balance is paid offline (bank
          // transfer, on arrival), so point to the booking instead.
          owing.length === 1 && (
            <button
              type="button"
              onClick={() => onSectionChange("bookings")}
              className="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-medium text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-800"
            >
              {__("View booking", "yatra")}
            </button>
          )
        )}
      </div>
    </div>
  );
};

interface DashboardProps {
  bookings: Booking[];
  payments: Payment[];
  displayProfile: CustomerProfile | null;
  stats: Array<{
    label: string;
    value: string | number;
    icon: React.ElementType;
    badge?: string;
  }>;
  notifications: any[];
  /** From Yatra Settings → General (company phone). */
  conciergePhone?: string;
  conciergeEmail?: string;
  onSectionChange: (section: string) => void;
  /**
   * Open a specific booking's detail view. Used by the "Upcoming
   * Trips" cards so clicking one deep-links to the booking detail
   * instead of dumping the user on the generic Bookings list.
   */
  onBookingOpen?: (bookingId: number) => void;
}

const Dashboard: React.FC<DashboardProps> = ({
  bookings,
  payments,
  displayProfile,
  stats,
  notifications,
  conciergePhone = "",
  conciergeEmail = "",
  onSectionChange,
  onBookingOpen,
}) => {
  const conciergeTel = phoneToTelHref(conciergePhone);
  const conciergeMail = String(conciergeEmail || "").trim();
  // Cancelled and refunded bookings are not upcoming trips, however far ahead
  // their travel date is — isUpcomingBooking() is shared with the Bookings page
  // and the "Upcoming Trips" count so all three agree.
  const upcomingBookings = bookings.filter(isUpcomingBooking).slice(0, 3);

  const recentBookings = bookings.length > 0 ? bookings.slice(0, 2) : [];

  const pendingPayments =
    payments.filter((p) => p.status === "pending").length > 0
      ? payments.filter((p) => p.status === "pending").slice(0, 2)
      : [];

  const displayNotifications = notifications;

  // Enhanced stats with colors and gradients
  const enhancedStats = [
    {
      ...stats[0],
      gradient: "from-yatra-primary to-yatra-primary-dark",
      bgColor: "bg-yatra-soft dark:bg-yatra-surface-dark-muted",
      iconColor: "text-yatra-primary dark:text-yatra-on-dark",
    },
    {
      ...stats[1],
      gradient: "from-emerald-500 to-emerald-600",
      bgColor: "bg-emerald-50 dark:bg-emerald-900/20",
      iconColor: "text-emerald-600 dark:text-emerald-400",
    },
    {
      ...stats[2],
      gradient: "from-amber-500 to-amber-600",
      bgColor: "bg-amber-50 dark:bg-amber-900/20",
      iconColor: "text-amber-600 dark:text-amber-400",
    },
    {
      ...stats[3],
      gradient: "from-purple-500 to-purple-600",
      bgColor: "bg-purple-50 dark:bg-purple-900/20",
      iconColor: "text-purple-600 dark:text-purple-400",
    },
  ];

  return (
    <div className="space-y-6">
      <BalanceDueBanner bookings={bookings} onSectionChange={onSectionChange} />
      {/* Welcome Banner */}
      <div
        className="yatra-dashboard-welcome relative overflow-hidden rounded-2xl p-8 shadow-xl"
        style={{
          background:
            "linear-gradient(135deg, var(--yatra-primary, #3b82f6) 0%, var(--yatra-primary-dark, #2563eb) 45%, var(--yatra-primary-darker, #1e40af) 100%)",
          color: "#ffffff",
        }}
      >
        <div className="relative z-10">
          <div className="flex items-start justify-between">
            <div>
              <h2
                className="text-lg font-bold mb-2"
                style={{ color: "#ffffff" }}
              >
                {sprintf(
                  // translators: %s: customer first name (or "Traveler" fallback).
                  __("Welcome back, %s!", "yatra"),
                  displayProfile?.name?.split(" ")[0] ||
                    __("Traveler", "yatra"),
                )}
              </h2>
              <p className="text-sm mb-4 text-white/90">
                {__("You have", "yatra")} {upcomingBookings.length}{" "}
                {upcomingBookings.length === 1
                  ? __("upcoming adventure", "yatra")
                  : __("upcoming adventures", "yatra")}{" "}
                {__("coming up", "yatra")}
              </p>
              <div className="flex flex-wrap gap-3 mt-4">
                <div
                  role="button"
                  tabIndex={0}
                  onClick={() => onSectionChange("bookings")}
                  className="px-4 py-2 rounded-lg text-sm font-medium transition-all flex items-center gap-2 hover:opacity-90 cursor-pointer"
                  style={{
                    backgroundColor: "rgba(255, 255, 255, 0.2)",
                    color: "#ffffff",
                    backdropFilter: "blur(8px)",
                  }}
                >
                  <Calendar className="w-4 h-4" style={{ color: "#ffffff" }} />
                  {__("View Calendar", "yatra")}
                </div>
                <div
                  role="button"
                  tabIndex={0}
                  onClick={() => onSectionChange("documents")}
                  className="px-4 py-2 rounded-lg text-sm font-medium transition-all flex items-center gap-2 hover:opacity-90 cursor-pointer"
                  style={{
                    backgroundColor: "rgba(255, 255, 255, 0.2)",
                    color: "#ffffff",
                    backdropFilter: "blur(8px)",
                  }}
                >
                  <FileText className="w-4 h-4" style={{ color: "#ffffff" }} />
                  {__("My Documents", "yatra")}
                </div>
              </div>
            </div>
            <div className="hidden md:block">
              <div
                className="w-24 h-24 rounded-full flex items-center justify-center"
                style={{
                  backgroundColor: "rgba(255, 255, 255, 0.1)",
                  backdropFilter: "blur(8px)",
                }}
              >
                <Plane className="w-12 h-12" style={{ color: "#ffffff" }} />
              </div>
            </div>
          </div>
        </div>
        <div
          className="absolute top-0 right-0 w-64 h-64 rounded-full -mr-32 -mt-32"
          style={{ backgroundColor: "rgba(255, 255, 255, 0.05)" }}
        ></div>
        <div
          className="absolute bottom-0 left-0 w-48 h-48 rounded-full -ml-24 -mb-24"
          style={{ backgroundColor: "rgba(255, 255, 255, 0.05)" }}
        ></div>
      </div>

      {/* Stats Grid */}
      <div className="yatra-dashboard-stats grid gap-3 sm:gap-4 grid-cols-2 lg:grid-cols-4">
        {enhancedStats.map((stat) => (
          <div
            key={stat.label}
            className={`yatra-stat-card yatra-stat-card-${stat.label.toLowerCase().replace(/\s+/g, "-")} group relative bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm hover:shadow-md transition-all overflow-hidden`}
          >
            <div className="p-4 sm:p-6">
              <div className="flex items-start justify-between mb-3 sm:mb-4">
                <div className={`p-2 sm:p-3 rounded-lg ${stat.bgColor}`}>
                  <stat.icon className={`w-6 h-6 ${stat.iconColor}`} />
                </div>
                {stat.badge && (
                  <span className="inline-flex text-xs px-2 py-1 rounded-full bg-yatra-chip-bg text-yatra-primary-dark dark:bg-yatra-surface-dark dark:text-yatra-primary-light font-medium">
                    {stat.badge}
                  </span>
                )}
              </div>
              <div>
                <p className="text-sm text-gray-500 dark:text-gray-400 mb-1">
                  {stat.label}
                </p>
                <p className="text-xl font-bold text-gray-900 dark:text-white">
                  {stat.value}
                </p>
              </div>
            </div>
            <div
              className={`absolute bottom-0 left-0 right-0 h-1 bg-gradient-to-r ${stat.gradient} opacity-0 group-hover:opacity-100 transition-opacity`}
            ></div>
          </div>
        ))}
      </div>

      {/* Main Content Grid */}
      <div className="grid gap-6 lg:grid-cols-3">
        {/* Upcoming Trips - Takes 2 columns */}
        <div className="yatra-dashboard-upcoming-trips lg:col-span-2 bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm overflow-hidden">
          <div className="yatra-dashboard-upcoming-trips-header p-6 border-b border-gray-100 dark:border-gray-700">
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-3">
                <div className="p-2 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg">
                  <Calendar className="w-5 h-5 text-emerald-600 dark:text-emerald-400" />
                </div>
                <div>
                  <h3 className="text-base font-semibold text-gray-900 dark:text-white">
                    {__("Upcoming Trips", "yatra")}
                  </h3>
                  <p className="text-sm text-gray-500 dark:text-gray-400">
                    {__("Your next adventures", "yatra")}
                  </p>
                </div>
              </div>
              {upcomingBookings.length > 0 && (
                <div
                  role="button"
                  tabIndex={0}
                  onClick={() => onSectionChange("bookings")}
                  className="text-sm text-yatra-primary dark:text-yatra-on-dark hover:text-yatra-primary-dark dark:hover:text-yatra-primary-light font-medium flex items-center gap-1 transition-colors cursor-pointer"
                >
                  {__("View all", "yatra")}
                  <ArrowRight className="w-4 h-4" />
                </div>
              )}
            </div>
          </div>
          <div className="p-6">
            {upcomingBookings.length > 0 ? (
              <div className="space-y-4">
                {upcomingBookings.map((booking) => {
                  // Each card was rendered with `cursor-pointer`, a
                  // hover-shadow and a `ChevronRight` affordance — i.e.
                  // styled as a clickable nav element — but had no
                  // onClick handler, so clicking did nothing. Deep-link
                  // into the booking detail view via the parent
                  // AccountPage so the user lands directly on the
                  // selected booking rather than the generic list.
                  const openBooking = () => {
                    const id = Number(booking.id);
                    if (!id) return;
                    if (onBookingOpen) {
                      onBookingOpen(id);
                    } else {
                      onSectionChange("bookings");
                    }
                  };
                  return (
                    <div
                      key={booking.id}
                      role="button"
                      tabIndex={0}
                      onClick={openBooking}
                      onKeyDown={(e) => {
                        if (e.key === "Enter" || e.key === " ") {
                          e.preventDefault();
                          openBooking();
                        }
                      }}
                      className="yatra-booking-card yatra-booking-card-upcoming group relative border border-gray-200 dark:border-gray-700 rounded-xl p-5 hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:shadow-md transition-all cursor-pointer bg-gradient-to-r from-white to-gray-50/50 dark:from-gray-800 dark:to-gray-800/50"
                    >
                      <div className="flex items-start gap-4">
                        <div className="flex-shrink-0">
                          <div className="w-12 h-12 bg-gradient-to-br from-yatra-primary to-yatra-primary-darker rounded-lg flex items-center justify-center shadow-sm">
                            <MapPin className="w-6 h-6 text-white" />
                          </div>
                        </div>
                        <div className="flex-1 min-w-0">
                          <div className="flex items-start justify-between gap-2 mb-2">
                            <h4 className="text-sm font-semibold text-gray-900 dark:text-white group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark transition-colors">
                              {booking.trip_title}
                            </h4>
                            <span className={getBadge(booking.booking_status)}>
                              {getStatusLabel(booking.booking_status)}
                            </span>
                          </div>
                          {booking.destination && (
<p className="text-sm text-gray-600 dark:text-gray-400 mb-2 flex items-center gap-2">
                            <MapPin className="w-4 h-4" />
                            {booking.destination}
                          </p>
)}
                          <div className="flex items-center gap-4 text-xs text-gray-500 dark:text-gray-400">
                            <span className="flex items-center gap-1">
                              <Calendar className="w-3.5 h-3.5" />
                              {formatTravelDateRange(
                                booking.travel_date,
                                booking.end_date,
                              )}
                            </span>
                            <span className="flex items-center gap-1">
                              <User className="w-3.5 h-3.5" />
                              {(() => {
                                // Use `travelers_count` for the count — see
                                // Booking interface comment in types.ts.
                                const n =
                                  Number(
                                    booking.travelers_count ??
                                      booking.travelers ??
                                      0,
                                  ) || 0;
                                // __() (not _n): make-pot misses _n() in the
                                // minified account bundle, so plurals stay
                                // English on the frontend. See BookingDetails.
                                return n === 1
                                  ? sprintf(__("%d Traveler", "yatra"), n)
                                  : sprintf(__("%d Travelers", "yatra"), n);
                              })()}
                            </span>
                          </div>
                        </div>
                        <ChevronRight className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark transition-colors flex-shrink-0" />
                      </div>
                    </div>
                  );
                })}
              </div>
            ) : (
              <div className="text-center py-12">
                <div className="w-16 h-16 bg-gray-100 dark:bg-gray-700 rounded-full flex items-center justify-center mx-auto mb-4">
                  <Calendar className="w-8 h-8 text-gray-400" />
                </div>
                <p className="text-gray-500 dark:text-gray-400 font-medium mb-1">
                  {__("No upcoming trips", "yatra")}
                </p>
                <p className="text-sm text-gray-400 dark:text-gray-500">
                  {__("Start planning your next adventure!", "yatra")}
                </p>
              </div>
            )}
          </div>
        </div>

        {/* Quick Actions & Notifications - Takes 1 column */}
        <div className="space-y-6">
          {/* Quick Actions */}
          <div className="yatra-dashboard-quick-actions bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm overflow-hidden">
            <div className="yatra-dashboard-quick-actions-header p-6 border-b border-gray-100 dark:border-gray-700">
              <div className="flex items-center gap-3">
                <div className="p-2 bg-purple-50 dark:bg-purple-900/20 rounded-lg">
                  <Sparkles className="w-5 h-5 text-purple-600 dark:text-purple-400" />
                </div>
                <h3 className="text-base font-semibold text-gray-900 dark:text-white">
                  {__("Quick Actions", "yatra")}
                </h3>
              </div>
            </div>
            <div className="p-6 space-y-3">
              <div
                role="button"
                tabIndex={0}
                onClick={() => onSectionChange("bookings")}
                className="w-full flex items-center justify-between p-4 border border-gray-200 dark:border-gray-700 rounded-lg hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:bg-yatra-hover-soft dark:hover:bg-yatra-hover-soft-dark transition-all group cursor-pointer text-sm"
              >
                <div className="flex items-center gap-3">
                  <Package className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                  <span className="font-medium text-gray-700 dark:text-gray-300 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark">
                    {__("View Bookings", "yatra")}
                  </span>
                </div>
                <ChevronRight className="w-4 h-4 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
              </div>
              <div
                role="button"
                tabIndex={0}
                onClick={() => onSectionChange("payments")}
                className="w-full flex items-center justify-between p-4 border border-gray-200 dark:border-gray-700 rounded-lg hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:bg-yatra-hover-soft dark:hover:bg-yatra-hover-soft-dark transition-all group cursor-pointer text-sm"
              >
                <div className="flex items-center gap-3">
                  <CreditCard className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                  <span className="font-medium text-gray-700 dark:text-gray-300 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark">
                    {__("Make Payment", "yatra")}
                  </span>
                </div>
                <ChevronRight className="w-4 h-4 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
              </div>
              <div
                role="button"
                tabIndex={0}
                onClick={() => onSectionChange("documents")}
                className="w-full flex items-center justify-between p-4 border border-gray-200 dark:border-gray-700 rounded-lg hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:bg-yatra-hover-soft dark:hover:bg-yatra-hover-soft-dark transition-all group cursor-pointer text-sm"
              >
                <div className="flex items-center gap-3">
                  <FileText className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                  <span className="font-medium text-gray-700 dark:text-gray-300 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark">
                    {__("My Documents", "yatra")}
                  </span>
                </div>
                <ChevronRight className="w-4 h-4 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
              </div>
              {conciergeTel ? (
                <a
                  href={conciergeTel}
                  className="w-full flex items-center justify-between p-4 border border-gray-200 dark:border-gray-700 rounded-lg hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:bg-yatra-hover-soft dark:hover:bg-yatra-hover-soft-dark transition-all group cursor-pointer text-sm no-underline text-inherit"
                >
                  <div className="flex items-center gap-3">
                    <LifeBuoy className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                    <span className="font-medium text-gray-700 dark:text-gray-300 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark">
                      {__("Call us", "yatra")}
                    </span>
                  </div>
                  <ChevronRight className="w-4 h-4 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                </a>
              ) : conciergeMail ? (
                <a
                  href={`mailto:${encodeURIComponent(conciergeMail)}`}
                  className="w-full flex items-center justify-between p-4 border border-gray-200 dark:border-gray-700 rounded-lg hover:border-yatra-border-hover dark:hover:border-yatra-border-hover-dark hover:bg-yatra-hover-soft dark:hover:bg-yatra-hover-soft-dark transition-all group cursor-pointer text-sm no-underline text-inherit"
                >
                  <div className="flex items-center gap-3">
                    <LifeBuoy className="w-5 h-5 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                    <span className="font-medium text-gray-700 dark:text-gray-300 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark">
                      {__("Email us", "yatra")}
                    </span>
                  </div>
                  <ChevronRight className="w-4 h-4 text-gray-400 group-hover:text-yatra-primary dark:group-hover:text-yatra-on-dark" />
                </a>
              ) : null}
            </div>
          </div>

          {/* Notifications */}
          <div className="yatra-dashboard-notifications bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm overflow-hidden">
            <div className="yatra-dashboard-notifications-header p-6 border-b border-gray-100 dark:border-gray-700">
              <div className="flex items-center gap-3">
                <div className="p-2 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                  <Bell className="w-5 h-5 text-amber-600 dark:text-amber-400" />
                </div>
                <div>
                  <h3 className="text-base font-semibold text-gray-900 dark:text-white">
                    {__("Notifications", "yatra")}
                  </h3>
                  <p className="text-xs text-gray-500 dark:text-gray-400">
                    {__("Updates & reminders", "yatra")}
                  </p>
                </div>
              </div>
            </div>
            <div className="p-6 space-y-3">
              {displayNotifications.length > 0 ? (
                displayNotifications.map((notif) => (
                  <div
                    key={notif.id}
                    className={`p-4 rounded-lg border ${
                      notif.type === "warning"
                        ? "bg-amber-50 dark:bg-amber-900/10 border-amber-200 dark:border-amber-800"
                        : "bg-yatra-soft dark:bg-yatra-hover-soft-dark border-yatra-border-subtle dark:border-yatra-border-dark"
                    }`}
                  >
                    <div className="flex items-start gap-3">
                      {notif.type === "warning" ? (
                        <AlertCircle className="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                      ) : (
                        <CheckCircle2 className="w-5 h-5 text-yatra-primary dark:text-yatra-on-dark flex-shrink-0 mt-0.5" />
                      )}
                      <div className="flex-1 min-w-0">
                        <p className="font-semibold text-sm text-gray-900 dark:text-white mb-1">
                          {notif.title}
                        </p>
                        <p className="text-xs text-gray-600 dark:text-gray-400 leading-relaxed">
                          {notif.message}
                        </p>
                      </div>
                    </div>
                  </div>
                ))
              ) : (
                <div className="text-center py-6">
                  <Bell className="w-8 h-8 text-gray-300 dark:text-gray-600 mx-auto mb-2" />
                  <p className="text-sm text-gray-400 dark:text-gray-500">
                    {__("No new notifications", "yatra")}
                  </p>
                </div>
              )}
            </div>
          </div>
        </div>
      </div>

      {/* Recent Activity Section */}
      {(recentBookings.length > 0 || pendingPayments.length > 0) && (
        <div className="yatra-dashboard-recent-activity bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm overflow-hidden">
          <div className="yatra-dashboard-recent-activity-header p-6 border-b border-gray-100 dark:border-gray-700">
            <div className="flex items-center gap-3">
              <div className="p-2 bg-yatra-soft dark:bg-yatra-surface-dark-muted rounded-lg">
                <Clock className="w-5 h-5 text-yatra-primary dark:text-yatra-on-dark" />
              </div>
              <div>
                <h3 className="text-base font-semibold text-gray-900 dark:text-white">
                  {__("Recent Activity", "yatra")}
                </h3>
                <p className="text-sm text-gray-500 dark:text-gray-400">
                  {__("Your latest updates", "yatra")}
                </p>
              </div>
            </div>
          </div>
          <div className="p-6">
            <div className="space-y-4">
              {recentBookings.map((booking) => (
                <div
                  key={booking.id}
                  className="flex items-center gap-4 pb-4 border-b border-gray-100 dark:border-gray-700 last:border-0 last:pb-0"
                >
                  <div className="w-10 h-10 bg-yatra-chip-bg dark:bg-yatra-surface-dark rounded-full flex items-center justify-center flex-shrink-0">
                    <CheckCircle2 className="w-5 h-5 text-yatra-primary dark:text-yatra-on-dark" />
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-gray-900 dark:text-white">
                      {__("Booking confirmed:", "yatra")} {booking.trip_title}
                    </p>
                    <p className="text-xs text-gray-500 dark:text-gray-400">
                      {formatDate(booking.booking_date || booking.created_at)}
                    </p>
                  </div>
                  <span className={getBadge(booking.booking_status)}>
                    {getStatusLabel(booking.booking_status)}
                  </span>
                </div>
              ))}
              {pendingPayments.map((payment) => (
                <div
                  key={payment.id}
                  className="flex items-center gap-4 pb-4 border-b border-gray-100 dark:border-gray-700 last:border-0 last:pb-0"
                >
                  <div className="w-10 h-10 bg-amber-100 dark:bg-amber-900/30 rounded-full flex items-center justify-center flex-shrink-0">
                    <Clock className="w-5 h-5 text-amber-600 dark:text-amber-400" />
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-gray-900 dark:text-white">
                      {__("Payment pending:", "yatra")}{" "}
                      {currency(payment.amount, payment.currency)}
                    </p>
                    <p className="text-xs text-gray-500 dark:text-gray-400">
                      {formatDate(payment.date)}
                    </p>
                  </div>
                  <span className={getBadge(payment.status)}>
                    {getStatusLabel(payment.status)}
                  </span>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default Dashboard;
