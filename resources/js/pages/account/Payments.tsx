import React from "react";
import {
  CreditCard,
  CheckCircle,
  Clock as ClockIcon,
  DollarSign as DollarSignIcon,
  Calendar as CalendarIcon,
  FileText as FileTextIcon,
  Eye,
  Download,
} from "lucide-react";
import { __ } from "../../lib/i18n";
import { formatDate, getBadge, getStatusLabel, currency, commonCurrency } from "./utils";
import { downloadInvoice, previewPaymentInvoice } from "./utils/downloads";
import type { Booking, Payment } from "./types";

interface PaymentsProps {
  payments: Payment[];
  onSectionChange: (section: string) => void;
  /** The customer's bookings: the source of totals (a booking may have no payment yet). */
  bookings?: Booking[];
}

function paymentTypeLabel(type: Payment["type"] | string): string {
  switch (type) {
    case "refund":
      return __("Refund", "yatra");
    case "deposit":
      return __("Deposit", "yatra");
    case "balance":
      return __("Balance", "yatra");
    case "installment":
      return __("Installment", "yatra");
    default:
      return type;
  }
}

const Payments: React.FC<PaymentsProps> = ({ payments, onSectionChange, bookings }) => {
  const displayPayments = payments;

  const bookingSummaries = React.useMemo(() => {
    const map = new Map<number, { total: number; paid: number; due: number }>();

    displayPayments.forEach((payment) => {
      if (typeof payment.booking_id !== "number") {
        return;
      }
      const total =
        typeof payment.booking_total_amount === "number"
          ? payment.booking_total_amount
          : null;
      const dueValue =
        typeof payment.booking_amount_due === "number"
          ? payment.booking_amount_due
          : null;
      const paidValue =
        typeof payment.booking_amount_paid === "number"
          ? payment.booking_amount_paid
          : null;
      const paid =
        paidValue ??
        (total !== null && dueValue !== null ? total - dueValue : null);
      const due =
        dueValue ?? (total !== null && paid !== null ? total - paid : null);
      const existing = map.get(payment.booking_id);
      const summary = {
        total: total ?? existing?.total ?? 0,
        paid: paid ?? existing?.paid ?? 0,
        due: due ?? existing?.due ?? 0,
      };

      // Prefer the latest (smallest due) snapshot
      if (!existing || summary.due < existing.due) {
        map.set(payment.booking_id, summary);
      }
    });

    return Array.from(map.values());
  }, [displayPayments]);

  const paymentStats = React.useMemo(() => {
    // Prefer the bookings: every booking counts, paid or not.
    if (Array.isArray(bookings) && bookings.length > 0) {
      const live = bookings.filter(
        (b) => !["cancelled", "refunded", "failed"].includes(String((b as any).booking_status || "")),
      );
      return {
        total: displayPayments.length,
        paid: live.filter((b) => (Number(b.amount_due) || 0) <= 0).length,
        pending: live.filter((b) => (Number(b.amount_due) || 0) > 0).length,
        totalPaidAmount: bookings.reduce((s, b) => s + (Number(b.amount_paid) || 0), 0),
        outstandingAmount: live.reduce((s, b) => s + (Number(b.amount_due) || 0), 0),
      };
    }
    const totals = bookingSummaries.reduce(
      (acc, summary) => {
        acc.totalAmount += summary.total;
        acc.paidAmount += summary.total - summary.due;
        acc.outstanding += summary.due;
        if (summary.due > 0) {
          acc.pendingBookings += 1;
        } else {
          acc.paidBookings += 1;
        }
        return acc;
      },
      {
        totalAmount: 0,
        paidAmount: 0,
        outstanding: 0,
        pendingBookings: 0,
        paidBookings: 0,
      },
    );

    return {
      total: displayPayments.length,
      paid: totals.paidBookings,
      pending: totals.pendingBookings,
      totalPaidAmount: totals.paidAmount,
      outstandingAmount: totals.outstanding,
    };
  }, [displayPayments, bookingSummaries, bookings]);

  const statsCurrency = React.useMemo(
    () =>
      commonCurrency(
        Array.isArray(bookings) && bookings.length > 0 ? (bookings as any[]) : (displayPayments as any[]),
      ),
    [bookings, displayPayments],
  );

  return (
    <div className="yatra-payments-page space-y-6">
      {/* Header */}
      <div className="yatra-payments-header bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl shadow-sm p-6">
        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
          <div>
            <h2 className="text-lg font-bold text-gray-900 dark:text-white flex items-center gap-3">
              <div className="p-2 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg">
                <CreditCard className="w-6 h-6 text-emerald-600 dark:text-emerald-400" />
              </div>
              {__("Payments & Invoices", "yatra")}
            </h2>
            <p className="text-sm text-gray-500 dark:text-gray-400 mt-2">
              {__(
                "Track deposits, balances, and installment schedules with secure payment links.",
                "yatra",
              )}
            </p>
          </div>
        </div>
      </div>

      {/* Payment Statistics */}
      <div className="yatra-payments-stats grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div className="yatra-payment-stat-card bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl p-4">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-xs text-gray-500 dark:text-gray-400 mb-1">
                {__("Total Payments", "yatra")}
              </p>
              <p className="text-xl font-bold text-gray-900 dark:text-white">
                {paymentStats.total}
              </p>
            </div>
            <div className="p-2 bg-yatra-soft dark:bg-yatra-surface-dark-muted rounded-lg">
              <CreditCard className="w-5 h-5 text-yatra-primary dark:text-yatra-on-dark" />
            </div>
          </div>
        </div>
        <div className="yatra-payment-stat-card bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl p-4">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-xs text-gray-500 dark:text-gray-400 mb-1">
                {__("Paid", "yatra")}
              </p>
              <p className="text-xl font-bold text-emerald-600 dark:text-emerald-400">
                {paymentStats.paid}
              </p>
              <p className="text-xs text-gray-400 dark:text-gray-500">
                {currency(paymentStats.totalPaidAmount, statsCurrency)}
              </p>
            </div>
            <div className="p-2 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg">
              <CheckCircle className="w-5 h-5 text-emerald-600 dark:text-emerald-400" />
            </div>
          </div>
        </div>
        <div className="yatra-payment-stat-card bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl p-4">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-xs text-gray-500 dark:text-gray-400 mb-1">
                {/* It counts bookings with a balance, not payment records. */}
                {__("Bookings with a balance", "yatra")}
              </p>
              <p className="text-xl font-bold text-amber-600 dark:text-amber-400">
                {paymentStats.pending}
              </p>
            </div>
            <div className="p-2 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
              <ClockIcon className="w-5 h-5 text-amber-600 dark:text-amber-400" />
            </div>
          </div>
        </div>
        <div className="yatra-payment-stat-card bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl p-4">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-xs text-gray-500 dark:text-gray-400 mb-1">
                {__("Outstanding", "yatra")}
              </p>
              <p className="text-xl font-bold text-gray-900 dark:text-white">
                {currency(paymentStats.outstandingAmount, statsCurrency)}
              </p>
            </div>
            <div className="p-2 bg-purple-50 dark:bg-purple-900/20 rounded-lg">
              <DollarSignIcon className="w-5 h-5 text-purple-600 dark:text-purple-400" />
            </div>
          </div>
        </div>
      </div>

      {/* Payments List */}
      {displayPayments.length === 0 ? (
        <div className="bg-white dark:bg-gray-800 border border-gray-100 dark:border-gray-700 rounded-xl p-12 text-center">
          <CreditCard className="w-16 h-16 text-gray-300 dark:text-gray-600 mx-auto mb-4" />
          <p className="text-gray-500 dark:text-gray-400 font-medium mb-1">
            {__("No payments found", "yatra")}
          </p>
          <p className="text-sm text-gray-400 dark:text-gray-500">
            {Array.isArray(bookings) && bookings.length > 0
              ? __("Payments you make on your bookings will appear here.", "yatra")
              : __("Payment history will appear here once you make a booking.", "yatra")}
          </p>
        </div>
      ) : (
        <div className="space-y-4">
          {displayPayments.map((payment) => {
            const bookingTotal =
              typeof payment.booking_total_amount === "number"
                ? payment.booking_total_amount
                : null;
            const bookingPaid =
              typeof payment.booking_amount_paid === "number"
                ? payment.booking_amount_paid
                : null;
            const bookingDue =
              typeof payment.booking_amount_due === "number"
                ? payment.booking_amount_due
                : null;
            const total = bookingTotal ?? payment.amount;
            const paid =
              bookingPaid ??
              (bookingDue !== null && bookingTotal !== null
                ? bookingTotal - bookingDue
                : payment.amount);
            const dueRaw =
              bookingDue ??
              (bookingTotal !== null ? bookingTotal - paid : total - paid);
            const due = Math.max(0, dueRaw || 0);
            const canPayRemaining =
              typeof payment.booking_id === "number" &&
              due > 0.01 &&
              !["", "0", "no", false].includes(
                (window as any).yatraAccountPage?.canPayOnline,
              ); // wp_localize_script turns false into "" 
            // A refund is money going back: no invoice or receipt for it.
            const isRefund = Number(payment.amount) < 0 || (payment as any).type === "refund";
            const isPaid =
              !isRefund && (payment.status === "paid" || payment.status === "completed");
            const isPending = payment.status === "pending";

            return (
              <div
                key={payment.id}
                className="group bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl shadow-sm hover:shadow-md transition-all overflow-hidden"
              >
                <div className="p-6">
                  {/* Header Row */}
                  <div className="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4 mb-4">
                    <div className="flex-1">
                      <div className="flex items-center gap-3 mb-2">
                        <div
                          className={`p-2 rounded-lg ${
                            payment.status === "paid"
                              ? "bg-emerald-50 dark:bg-emerald-900/20"
                              : payment.status === "pending"
                                ? "bg-amber-50 dark:bg-amber-900/20"
                                : "bg-gray-50 dark:bg-gray-700"
                          }`}
                        >
                          <CreditCard
                            className={`w-5 h-5 ${
                              payment.status === "paid"
                                ? "text-emerald-600 dark:text-emerald-400"
                                : payment.status === "pending"
                                  ? "text-amber-600 dark:text-amber-400"
                                  : "text-gray-400"
                            }`}
                          />
                        </div>
                        <div className="flex-1">
                          <p className="text-xs uppercase tracking-wider text-gray-500 dark:text-gray-400 font-medium mb-1">
                            {payment.reference}
                          </p>
                          <h3 className="text-base font-bold text-gray-900 dark:text-white mb-1">
                            {__("Booking", "yatra")}: {payment.booking_number}
                          </h3>
                          <p className="text-sm text-gray-600 dark:text-gray-400 flex items-center gap-1">
                            <CalendarIcon className="w-4 h-4" />
                            {formatDate(payment.date)}
                          </p>
                        </div>
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-2 items-start">
                      <span className={getBadge(payment.status)}>
                        {getStatusLabel(payment.status)}
                      </span>
                      <span className="px-3 py-1 rounded-lg text-xs font-medium bg-yatra-soft dark:bg-yatra-surface-dark-muted text-yatra-primary-dark dark:text-yatra-primary-light capitalize">
                        {paymentTypeLabel(payment.type)}
                      </span>
                    </div>
                  </div>

                  {/* Details Grid */}
                  <div className="yatra-payment-details grid grid-cols-2 md:grid-cols-3 gap-4 p-4 bg-gray-50 dark:bg-gray-900/50 rounded-lg mb-4">
                    <div>
                      <p className="text-xs text-gray-500 dark:text-gray-400 mb-1 flex items-center gap-1">
                        <DollarSignIcon className="w-3.5 h-3.5" />
                        {__("Amount", "yatra")}
                      </p>
                      <p className="text-sm font-semibold text-gray-900 dark:text-white">
                        {currency(payment.amount, payment.currency)}
                      </p>
                    </div>
                    <div>
                      <p className="text-xs text-gray-500 dark:text-gray-400 mb-1 flex items-center gap-1">
                        <CreditCard className="w-3.5 h-3.5" />
                        {__("Payment Method", "yatra")}
                      </p>
                      <p className="text-sm font-semibold text-gray-900 dark:text-white">
                        {payment.method_label || payment.method}
                      </p>
                    </div>
                    <div>
                      <p className="text-xs text-gray-500 dark:text-gray-400 mb-1 flex items-center gap-1">
                        <CalendarIcon className="w-3.5 h-3.5" />
                        {__("Payment Date", "yatra")}
                      </p>
                      <p className="text-sm font-semibold text-gray-900 dark:text-white">
                        {formatDate(payment.date)}
                      </p>
                    </div>
                  </div>

                  {/* Action Buttons */}
                  <div className="yatra-payment-actions flex flex-wrap gap-3">
                    {/* Download Invoice - show for paid/completed payments */}
                    {isPaid && (
                      <button
                        type="button"
                        onClick={async () => {
                          try {
                            await downloadInvoice(payment.id);
                          } catch (err) {
                            alert(
                              err instanceof Error
                                ? err.message
                                : __("Download failed.", "yatra"),
                            );
                          }
                        }}
                        className="yatra-payment-action yatra-payment-action-invoice inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium"
                        style={{ backgroundColor: "#059669", color: "#ffffff" }}
                      >
                        <Download className="w-4 h-4" />
                        {__("Download Invoice", "yatra")}
                      </button>
                    )}
                    {isPaid && (
                      <button
                        type="button"
                        onClick={async () => {
                          try {
                            await previewPaymentInvoice(payment.id);
                          } catch (err) {
                            alert(
                              err instanceof Error
                                ? err.message
                                : __("Could not open receipt.", "yatra"),
                            );
                          }
                        }}
                        className="yatra-payment-action yatra-payment-action-receipt inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium"
                        style={{
                          backgroundColor: "var(--yatra-primary-dark, #2563eb)",
                          color: "#ffffff",
                        }}
                      >
                        <FileTextIcon className="w-4 h-4" />
                        {__("View Receipt", "yatra")}
                      </button>
                    )}
                    {isPending && !canPayRemaining && (
                      <button
                        type="button"
                        className="yatra-payment-action inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-medium"
                      >
                        <ClockIcon className="w-4 h-4" />
                        {__("Pending approval", "yatra")}
                      </button>
                    )}
                    <button
                      type="button"
                      onClick={() => onSectionChange("bookings")}
                      className="yatra-payment-action yatra-payment-action-booking inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors text-sm font-medium"
                    >
                      <Eye className="w-4 h-4" />
                      {__("View Booking Details", "yatra")}
                    </button>
                  </div>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
};

export default Payments;
