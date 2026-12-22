/**
 * Booking view: the travel agency that made this booking (Pro "Travel
 * Agencies" module). Shown only while the module is enabled; an editor can
 * link the booking to an agency or remove the link.
 *
 * @package Yatra
 */

import React, { useEffect, useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Briefcase } from "lucide-react";
import { __, sprintf } from "../../lib/i18n";
import { apiClient } from "../../lib/api-client";
import { Card, CardContent, CardHeader, CardTitle } from "../ui/card";
import { Button } from "../ui/button";
import { Select } from "../ui/select";
import { useToast } from "../ui/toast";
import { AgencyLink } from "../common/EntityLinks";

interface Props {
  bookingId: number;
  canEdit: boolean;
}

export const TravelAgencyPanel: React.FC<Props> = ({ bookingId, canEdit }) => {
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const [editing, setEditing] = useState(false);
  const [choice, setChoice] = useState<string>("0");
  const [saving, setSaving] = useState(false);

  const { data, isLoading, isError } = useQuery({
    queryKey: ["booking-travel-agency", bookingId],
    queryFn: async () => await apiClient.get(`/bookings/${bookingId}/travel-agency`),
    enabled: bookingId > 0,
  });
  const agency = (data as any)?.data?.agency ?? null;
  const agencies: { id: number; name: string; discount?: string }[] = (data as any)?.data?.agencies ?? [];

  // The agency discount already in this booking's price (Yatra Pro 3.3.4+).
  const given: { label: string; agency_id?: number } | null =
    (data as any)?.data?.agency_discount ?? null;
  const discountOf = (id: number): string =>
    given ? "" : agencies.find((a) => a.id === id)?.discount || "";
  const [applyDiscount, setApplyDiscount] = useState(true);

  useEffect(() => {
    setChoice(agency ? String(agency.id) : "0");
  }, [agency?.id]);

  if (isLoading || (!agency && !canEdit && !isError)) {
    return null;
  }

  // Never say "not booked through an agency" when we simply couldn't ask.
  if (isError) {
    return (
      <Card data-testid="booking-travel-agency-card">
        <CardHeader className="pb-2">
          <CardTitle className="text-base flex items-center gap-2">
            <Briefcase className="w-4 h-4" />
            {__("Travel Agency", "yatra")}
          </CardTitle>
        </CardHeader>
        <CardContent className="text-sm text-gray-500 dark:text-gray-400">
          {__("The travel agency for this booking could not be loaded.", "yatra")}
        </CardContent>
      </Card>
    );
  }

  const save = async (agencyId: number, withDiscount: boolean) => {
    setSaving(true);
    try {
      const res: any = await apiClient.post(`/bookings/${bookingId}/travel-agency`, {
        agency_id: agencyId,
        ...(withDiscount ? { apply_discount: true } : {}),
      });
      if (res?.discount_applied === false) {
        // The link is saved, but the price stayed as it was: say why.
        showToast(res?.message || __("The discount could not be applied.", "yatra"), "warning", 10000);
      } else {
        showToast(res?.message || __("Saved.", "yatra"), "success");
      }
      // Price, and whether the balance is settled on the agency's statement.
      queryClient.invalidateQueries({ queryKey: ["booking", String(bookingId)] });
      queryClient.invalidateQueries({ queryKey: ["booking", bookingId] });
      setEditing(false);
      queryClient.invalidateQueries({ queryKey: ["booking-travel-agency", bookingId] });
      queryClient.invalidateQueries({ queryKey: ["booking-activity", bookingId] });
    } catch (e: any) {
      showToast(e?.message || __("Could not be saved.", "yatra"), "error");
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card data-testid="booking-travel-agency-card">
      <CardHeader className="pb-2">
        <CardTitle className="text-base flex items-center gap-2">
          <Briefcase className="w-4 h-4" />
          {__("Travel Agency", "yatra")}
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-3 text-sm">
        {!editing ? (
          <>
            {agency ? (
              <div>
                <div className="font-medium">
                  <AgencyLink id={agency.id}>{agency.name}</AgencyLink>
                </div>
                <div className="text-gray-600 dark:text-gray-300">
                  {agency.contact_name ? `${agency.contact_name} · ` : ""}
                  {agency.email}
                </div>
                {agency.billing_email && agency.billing_email !== agency.email ? (
                  <div className="text-gray-500 dark:text-gray-400">
                    {__("Billing:", "yatra")} {agency.billing_email}
                  </div>
                ) : null}
                {given ? (
                  <div className="text-gray-600 dark:text-gray-300">
                    {sprintf(
                      given.agency_id && Number(given.agency_id) !== Number(agency.id)
                        ? /* translators: %s: name of the discount, e.g. "Agency discount (10%)". */
                          __("%s of an earlier agency is still included in the price.", "yatra")
                        : /* translators: %s: name of the discount, e.g. "Agency discount (10%)". */
                          __("%s is included in the price.", "yatra"),
                      given.label,
                    )}
                  </div>
                ) : canEdit && discountOf(agency.id) ? (
                  <Button
                    size="sm"
                    variant="outline"
                    className="mt-2"
                    disabled={saving}
                    onClick={() => save(agency.id, true)}
                  >
                    {sprintf(
                      /* translators: %s: name of the discount, e.g. "Agency discount (10%)". */
                      __("Apply %s", "yatra"),
                      discountOf(agency.id),
                    )}
                  </Button>
                ) : null}
                <div className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                  {__("The contact details on this booking are the guest's.", "yatra")}
                </div>
              </div>
            ) : (
              <div className="text-gray-500 dark:text-gray-400">
                {__("Not booked through an agency.", "yatra")}
                {given ? (
                  <div className="text-gray-600 dark:text-gray-300">
                    {sprintf(
                      /* translators: %s: name of the discount, e.g. "Agency discount (10%)". */
                      __("%s of an earlier agency is still included in the price.", "yatra"),
                      given.label,
                    )}
                  </div>
                ) : null}
              </div>
            )}
            {canEdit && agencies.length > 0 ? (
              <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                {agency ? __("Change", "yatra") : __("Link to an agency", "yatra")}
              </Button>
            ) : null}
          </>
        ) : (
          <div className="space-y-2">
            <Select
              value={choice}
              onChange={(e) => setChoice(e.target.value)}
              aria-label={__("Travel Agency", "yatra")}
            >
              <option value="0">{__("No agency", "yatra")}</option>
              {agencies.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name}
                </option>
              ))}
            </Select>
            {discountOf(Number(choice)) ? (
              <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                <input
                  type="checkbox"
                  checked={applyDiscount}
                  onChange={(e) => setApplyDiscount(e.target.checked)}
                />
                {sprintf(
                  /* translators: %s: name of the discount, e.g. "Agency discount (10%)". */
                  __("Apply %s", "yatra"),
                  discountOf(Number(choice)),
                )}
              </label>
            ) : null}
            <div className="flex gap-2">
              <Button
                size="sm"
                onClick={() =>
                  save(
                    Number(choice),
                    applyDiscount && discountOf(Number(choice)) !== "",
                  )
                }
                disabled={saving}
              >
                {saving ? __("Saving…", "yatra") : __("Save", "yatra")}
              </Button>
              <Button size="sm" variant="ghost" onClick={() => setEditing(false)}>
                {__("Cancel", "yatra")}
              </Button>
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  );
};

export default TravelAgencyPanel;
