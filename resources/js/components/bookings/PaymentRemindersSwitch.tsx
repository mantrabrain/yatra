/**
 * Booking view: automatic payment reminders on or off for this one booking
 * (Yatra Pro "Scheduled Payments"). Shown only when the installed Pro version
 * has the switch; a booking paid by invoice never gets such reminders.
 */
import React, { useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { __ } from "../../lib/i18n";
import { apiService } from "../../lib/api-client";
import { useToast } from "../ui/toast";

interface Props {
  bookingId: number;
  off: boolean;
  byInvoice: boolean;
  canEdit: boolean;
}

export const PaymentRemindersSwitch: React.FC<Props> = ({
  bookingId,
  off,
  byInvoice,
  canEdit,
}) => {
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const [current, setCurrent] = useState(off);
  const [saving, setSaving] = useState(false);

  React.useEffect(() => setCurrent(off), [off]);

  if (!(window as any).yatraAdmin?.paymentRemindersSwitch) {
    return null;
  }
  if (byInvoice) {
    return (
      <p className="text-xs text-gray-500 dark:text-gray-400">
        {__(
          "Paid by invoice: no automatic payment reminders are sent.",
          "yatra",
        )}
      </p>
    );
  }

  const toggle = async () => {
    setSaving(true);
    try {
      const res: any = await apiService.setBookingPaymentReminders(
        bookingId,
        current,
      );
      setCurrent(!current);
      showToast(res?.message || __("Saved.", "yatra"), "success");
      queryClient.invalidateQueries({ queryKey: ["booking-activity", bookingId] });
    } catch (e: any) {
      showToast(e?.message || __("Could not be saved.", "yatra"), "error");
    } finally {
      setSaving(false);
    }
  };

  return (
    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
      <input
        type="checkbox"
        checked={!current}
        disabled={!canEdit || saving}
        onChange={toggle}
      />
      {__("Send automatic payment reminders for this booking", "yatra")}
    </label>
  );
};

export default PaymentRemindersSwitch;
