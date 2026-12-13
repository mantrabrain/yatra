import React, { useState, useEffect, useRef } from "react";
import {
  Card,
  CardHeader,
  CardTitle,
  CardDescription,
  CardContent,
} from "../components/ui/card";
import { Button } from "../components/ui/button";
import { Badge } from "../components/ui/badge";
import { Switch } from "../components/ui/switch";
import { useToast } from "../components/ui/toast";
import {
  Calendar,
  CheckCircle,
  XCircle,
  RefreshCw,
  Settings,
  ExternalLink,
  ArrowLeft,
  X,
} from "lucide-react";
import { apiService } from "../lib/api-client";
import { __, sprintf } from "../lib/i18n";

interface GoogleCalendarSettings {
  connected: boolean;
  calendar_id: string;
  calendar_name: string;
  auto_sync: boolean;
  sync_bookings: boolean;
  sync_departures: boolean;
  send_invitations: boolean;
  reminder_days: number[];
  /** Pro 3.0.13+. Absent on an older Pro, which is how we detect support. */
  add_guests?: boolean;
  /** Pro 3.0.13+. Absent on an older Pro. */
  combine_bookings?: boolean;
  /** IANA time zone for calendar events; "" = the site's time zone. */
  timezone?: string;
  /** Event text templates; "" = the built-in text. Present on a Pro that supports them. */
  event_title_template?: string;
  event_details_template?: string;
  departure_title_template?: string;
  last_sync: string | null;
}

/** Why one booking failed to sync. Sent by a Pro that reports failures. */
interface SyncFailure {
  booking_id: number;
  reference?: string;
  reason: string;
}

/** Most failures listed on screen; the rest are in the log. */
const MAX_FAILURES_SHOWN = 50;

/** The `failures` list from a sync response; [] from an older Pro. */
const readFailures = (data: any): SyncFailure[] =>
  Array.isArray(data?.failures)
    ? data.failures.filter(
        (f: any) => f && typeof f.reason === "string" && f.reason !== "",
      )
    : [];

const GoogleCalendar: React.FC = () => {
  const [settings, setSettings] = useState<GoogleCalendarSettings | null>(null);
  const [loading, setLoading] = useState(true);
  const [connecting, setConnecting] = useState(false);
  const [syncing, setSyncing] = useState(false);
  const [newReminderDay, setNewReminderDay] = useState("");
  const [reminderError, setReminderError] = useState("");
  const [resyncing, setResyncing] = useState(false);
  const [resyncProgress, setResyncProgress] = useState<{
    processed: number;
    total: number;
    created: number;
    updated: number;
    deleted: number;
    failed: number;
  } | null>(null);
  const [syncFailures, setSyncFailures] = useState<SyncFailure[]>([]);
  const { showToast } = useToast();
  // Named zones from PHP (timezone_identifiers_list), already sorted. Keep a
  // saved value selectable even if this list somehow lacks it.
  const timeZoneIds: string[] = (() => {
    const raw = (window as any).yatraAdmin?.timeZoneIdentifiers;
    const ids: string[] = Array.isArray(raw)
      ? raw.filter((x: unknown): x is string => typeof x === "string" && x !== "")
      : [];
    const saved = settings?.timezone || "";
    return saved !== "" && !ids.includes(saved) ? [saved, ...ids] : ids;
  })();
  // This dashboard lives under Settings → Integration; the Back button returns
  // there (and deep-links the Integration section via ?section=integration).
  const adminUrl = (window as any).yatraAdmin?.adminUrl || "admin.php";
  const settingsIntegrationUrl = `${adminUrl}?page=yatra&subpage=settings&section=integration`;



  // Event text templates are edited locally and saved with one button —
  // saving on every keystroke would rebuild nothing but cost a request each.
  const [templates, setTemplates] = useState({
    event_title_template: "",
    event_details_template: "",
    departure_title_template: "",
  });
  const [savingTemplates, setSavingTemplates] = useState(false);
  // Fill the fields once, when settings first arrive — not on every settings
  // change, or toggling a switch above would wipe unsaved template edits.
  const templatesLoaded = useRef(false);
  useEffect(() => {
    if (settings && !templatesLoaded.current) {
      templatesLoaded.current = true;
      setTemplates({
        event_title_template: settings.event_title_template || "",
        event_details_template: settings.event_details_template || "",
        departure_title_template: settings.departure_title_template || "",
      });
    }
  }, [settings]);

  const saveTemplates = async () => {
    setSavingTemplates(true);
    try {
      const response = await apiService.updateGoogleCalendarSettings(templates);
      if (response && response.success === false) {
        throw new Error(response.message || "");
      }
      setSettings((prev) => (prev ? { ...prev, ...templates } : null));
      showToast(__("Event text saved"), "success");
    } catch (error: any) {
      showToast(error?.message || __("Failed to update settings"), "error");
    } finally {
      setSavingTemplates(false);
    }
  };

  // A failed Google connection returns here as ?gcal_error=<reason> (Yatra Pro
  // 3.3.3+; WordPress strips a plain `error` argument from admin addresses).
  // It was never shown, so a refused connection looked like nothing happened.
  const [connectError, setConnectError] = useState<string>(() => {
    try {
      return new URLSearchParams(window.location.search).get("gcal_error") || "";
    } catch {
      return "";
    }
  });

  useEffect(() => {
    fetchSettings();
    if (connectError) {
      // Drop it from the address so a reload doesn't show it again.
      const params = new URLSearchParams(window.location.search);
      params.delete("gcal_error");
      window.history.replaceState(null, "", `${window.location.pathname}?${params.toString()}`);
    }
  }, []);

  const fetchSettings = async () => {
    try {
      const response = await apiService.getGoogleCalendarSettings();
      setSettings(response.data);
    } catch (error) {
      console.error("Failed to fetch settings:", error);
    } finally {
      setLoading(false);
    }
  };

  const handleConnect = async () => {
    setConnecting(true);
    try {
      const data = await apiService.connectGoogleCalendar();

      if (data.success && data.data.auth_url) {
        // Redirect to Google OAuth
        window.location.href = data.data.auth_url;
      } else {
        showToast(data.message || __("Failed to connect"), "error");
      }
    } catch (error) {
      showToast(__("Failed to connect to Google Calendar"), "error");
    } finally {
      setConnecting(false);
    }
  };

  const handleDisconnect = async () => {
    if (!confirm(__("Are you sure you want to disconnect Google Calendar?"))) {
      return;
    }

    try {
      await apiService.disconnectGoogleCalendar();
      showToast(__("Disconnected successfully"), "success");
      fetchSettings();
    } catch (error) {
      showToast(__("Failed to disconnect"), "error");
    }
  };

  const handleSyncAll = async () => {
    setSyncing(true);
    setSyncFailures([]);
    try {
      const data = await apiService.syncAllGoogleCalendar();

      if (data.success) {
        const failures = readFailures(data.data);
        setSyncFailures(failures);
        // Say how many failed instead of a plain "successfully" when some did.
        if (Number(data.data?.failed) > 0) {
          showToast(data.message || __("Sync finished with failures"), "warning");
        } else {
          showToast(__("Sync completed successfully"), "success");
        }
        fetchSettings();
      } else {
        showToast(data.message || __("Sync failed"), "error");
      }
    } catch (error) {
      showToast(__("Failed to sync bookings"), "error");
    } finally {
      setSyncing(false);
    }
  };

  /**
   * Full resync: walks every booking, repairing whatever it finds — creating
   * missing events, re-pushing existing ones, recreating any deleted in Google
   * and removing events for cancelled bookings. Runs in batches so a large
   * calendar can't time out, looping until the server reports done.
   */
  const handleResync = async () => {
    const confirmed = window.confirm(
      __(
        "Resync every booking with Google Calendar? Existing events are updated in place, missing ones are recreated, and events for cancelled bookings are removed. This can take a while on a large calendar.",
      ),
    );
    if (!confirmed) {
      return;
    }

    setResyncing(true);
    setSyncFailures([]);
    const failures: SyncFailure[] = [];
    const totals = {
      processed: 0,
      total: 0,
      created: 0,
      updated: 0,
      deleted: 0,
      failed: 0,
    };
    setResyncProgress({ ...totals });

    try {
      let cursor: number | null = 0;
      // Hard stop: a server that never reports `done` must not spin forever.
      for (let guard = 0; guard < 2000 && cursor !== null; guard++) {
        const response: any = await apiService.resyncGoogleCalendar(cursor);
        const data = response?.data ?? response;

        if (!response?.success && !data?.success) {
          throw new Error(response?.message || __("Resync failed"));
        }

        totals.processed += Number(data.processed) || 0;
        totals.created += Number(data.created) || 0;
        totals.updated += Number(data.updated) || 0;
        totals.deleted += Number(data.deleted) || 0;
        totals.failed += Number(data.failed) || 0;
        failures.push(...readFailures(data));
        if (data.total) {
          totals.total = Number(data.total) || 0;
        }
        setResyncProgress({ ...totals });

        // `Number(null)` is 0, so a missing cursor must be checked before
        // converting — otherwise the loop would restart from the beginning.
        const next =
          data.done || data.next_cursor == null
            ? null
            : Number(data.next_cursor);

        // The cursor is a booking id and must strictly advance. Refusing to go
        // backwards means a bad response ends the run instead of re-walking
        // the same bookings (and re-calling Google) until the guard trips.
        cursor = next !== null && next > cursor ? next : null;
      }

      showToast(
        sprintf(
          /* translators: %1$d created, %2$d updated, %3$d removed, %4$d failed. */
          __(
            "Resync complete — %1$d created, %2$d updated, %3$d removed, %4$d failed.",
          ),
          totals.created,
          totals.updated,
          totals.deleted,
          totals.failed,
        ),
        totals.failed > 0 ? "warning" : "success",
      );
      fetchSettings();
    } catch (error: any) {
      // The endpoint lives in Yatra Pro. A site that updated the free plugin
      // first has no route yet, and "404" tells the admin nothing useful.
      const status = error?.response?.status ?? error?.status;
      const code = error?.response?.data?.code ?? error?.code;
      const missingRoute = status === 404 || code === "rest_no_route";

      showToast(
        missingRoute
          ? __(
              "Resync needs a newer version of Yatra Pro. Please update Yatra Pro and try again.",
            )
          : error?.message || __("Resync failed"),
        "error",
      );
    } finally {
      // Also after an error: what failed before it is still worth showing.
      setSyncFailures(failures);
      setResyncing(false);
    }
  };

  const handleSettingChange = async (
    key: keyof GoogleCalendarSettings,
    value: any,
  ) => {
    try {
      await apiService.updateGoogleCalendarSettings({ [key]: value });
      setSettings((prev) => (prev ? { ...prev, [key]: value } : null));
      showToast(__("Settings updated"), "success");
    } catch (error) {
      showToast(__("Failed to update settings"), "error");
    }
  };

  /** Google rejects an event carrying more than 5 reminder overrides. */
  const MAX_REMINDERS = 5;

  const addReminderDay = () => {
    const days = Number(newReminderDay);
    if (!Number.isInteger(days) || days <= 0) {
      setReminderError(__("Enter a whole number of days, 1 or more."));
      return;
    }
    const current = settings?.reminder_days ?? [];
    if (current.includes(days)) {
      setReminderError(__("That reminder already exists."));
      return;
    }
    if (current.length >= MAX_REMINDERS) {
      setReminderError(
        __("Google allows at most 5 reminders on an event."),
      );
      return;
    }
    setReminderError("");
    const next = [...current, days].sort((a, b) => b - a);
    setNewReminderDay("");
    handleSettingChange("reminder_days", next);
  };

  const removeReminderDay = (days: number) => {
    setReminderError("");
    handleSettingChange(
      "reminder_days",
      (settings?.reminder_days ?? []).filter((d) => d !== days),
    );
  };

  if (loading) {
    return (
      <div className="flex items-center justify-center h-64">
        <RefreshCw className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    );
  }

  return (
    <div className="space-y-6 p-6">
      {/* Back to Settings → Integration */}
      <a
        href={settingsIntegrationUrl}
        className="inline-flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200"
      >
        <ArrowLeft className="w-4 h-4" />
        {__("Back to Settings → Integration")}
      </a>

      {connectError && (
        <div
          role="alert"
          data-testid="gcal-connect-error"
          className="flex items-start gap-2 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300"
        >
          <XCircle className="w-4 h-4 mt-0.5 flex-shrink-0" />
          <div className="flex-1">
            <strong>{__("Google Calendar could not be connected.")}</strong>{" "}
            {connectError}
          </div>
          <button
            type="button"
            onClick={() => setConnectError("")}
            className="text-red-700 hover:text-red-900 dark:text-red-300"
            aria-label={__("Dismiss")}
          >
            ×
          </button>
        </div>
      )}

      {/* Header */}
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 dark:text-white flex items-center gap-3">
            <Calendar className="w-8 h-8 text-blue-600" />
            {__("Google Calendar Integration")}
          </h1>
          <p className="text-gray-600 dark:text-gray-400 mt-2">
            {__(
              "Automatically sync your bookings and departures to Google Calendar",
            )}
          </p>
        </div>
      </div>

      {/* Connection Status Card */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center justify-between">
            <span>{__("Connection Status")}</span>
            {settings?.connected ? (
              <Badge className="bg-green-100 text-green-800 dark:bg-green-900/20 dark:text-green-400">
                <CheckCircle className="w-4 h-4 mr-1" />
                {__("Connected")}
              </Badge>
            ) : (
              <Badge className="bg-gray-100 text-gray-800 dark:bg-gray-800 dark:text-gray-300">
                <XCircle className="w-4 h-4 mr-1" />
                {__("Not Connected")}
              </Badge>
            )}
          </CardTitle>
          <CardDescription>
            {settings?.connected
              ? __("Your Google Calendar is connected and ready to sync")
              : __("Connect your Google account to start syncing bookings")}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {settings?.connected ? (
            <>
              <div className="bg-blue-50 dark:bg-blue-900/10 border border-blue-200 dark:border-blue-800 rounded-lg p-4">
                <div className="flex items-start gap-3">
                  <Calendar className="w-5 h-5 text-blue-600 dark:text-blue-400 mt-0.5" />
                  <div className="flex-1">
                    <p className="font-medium text-gray-900 dark:text-white">
                      {settings.calendar_name || __("Primary Calendar")}
                    </p>
                    <p className="text-sm text-gray-600 dark:text-gray-400 mt-1">
                      {__("Calendar ID")}: {settings.calendar_id}
                    </p>
                    {settings.last_sync && (
                      <p className="text-xs text-gray-500 dark:text-gray-500 mt-2">
                        {__("Last synced")}:{" "}
                        {new Date(settings.last_sync).toLocaleString()}
                      </p>
                    )}
                  </div>
                </div>
              </div>

              <div className="flex gap-3">
                <Button
                  onClick={handleSyncAll}
                  disabled={syncing || resyncing}
                  className="flex-1"
                >
                  {syncing ? (
                    <>
                      <RefreshCw className="w-4 h-4 mr-2 animate-spin" />
                      {__("Syncing...")}
                    </>
                  ) : (
                    <>
                      <RefreshCw className="w-4 h-4 mr-2" />
                      {__("Sync All Bookings")}
                    </>
                  )}
                </Button>
                <Button
                  variant="outline"
                  onClick={handleResync}
                  disabled={resyncing || syncing}
                  className="flex-1"
                  title={__(
                    "Re-push every booking: updates existing events, recreates missing ones and removes events for cancelled bookings.",
                  )}
                >
                  {resyncing ? (
                    <>
                      <RefreshCw className="w-4 h-4 mr-2 animate-spin" />
                      {resyncProgress && resyncProgress.total > 0
                        ? sprintf(
                            /* translators: %1$d: bookings processed so far, %2$d: total bookings. */
                            __("Resyncing %1$d/%2$d…"),
                            resyncProgress.processed,
                            resyncProgress.total,
                          )
                        : __("Resyncing…")}
                    </>
                  ) : (
                    <>
                      <RefreshCw className="w-4 h-4 mr-2" />
                      {__("Resync Everything")}
                    </>
                  )}
                </Button>
                <Button
                  variant="outline"
                  onClick={handleDisconnect}
                  className="text-red-600 hover:text-red-700 hover:bg-red-50 dark:hover:bg-red-900/10"
                >
                  {__("Disconnect")}
                </Button>
              </div>
              {resyncProgress && !resyncing && (
                <p className="mt-2 text-xs text-gray-500 dark:text-gray-400">
                  {sprintf(
                    /* translators: %1$d created, %2$d updated, %3$d removed, %4$d failed. */
                    __(
                      "Last resync: %1$d created, %2$d updated, %3$d removed, %4$d failed.",
                    ),
                    resyncProgress.created,
                    resyncProgress.updated,
                    resyncProgress.deleted,
                    resyncProgress.failed,
                  )}
                </p>
              )}
              {syncFailures.length > 0 && (
                <div className="mt-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-900/10 dark:text-amber-200">
                  <p className="font-medium">
                    {__("Bookings that could not be synced:")}
                  </p>
                  <ul className="mt-1 list-disc space-y-1 pl-5">
                    {syncFailures.slice(0, MAX_FAILURES_SHOWN).map((f, i) => (
                      <li key={`${f.booking_id}-${i}`}>
                        {sprintf(
                          /* translators: %1$s: booking ID with its reference, %2$s: why it failed. */
                          __("Booking %1$s: %2$s"),
                          f.reference
                            ? `#${f.booking_id} (${f.reference})`
                            : `#${f.booking_id}`,
                          f.reason,
                        )}
                      </li>
                    ))}
                  </ul>
                  {syncFailures.length > MAX_FAILURES_SHOWN && (
                    <p className="mt-1">
                      {sprintf(
                        /* translators: %d: number of failures not listed. */
                        __("…and %d more. See Tools → Logs for the full list."),
                        syncFailures.length - MAX_FAILURES_SHOWN,
                      )}
                    </p>
                  )}
                </div>
              )}
            </>
          ) : (
            <Button
              onClick={handleConnect}
              disabled={connecting}
              className="w-full"
              size="lg"
            >
              {connecting ? (
                <>
                  <RefreshCw className="w-5 h-5 mr-2 animate-spin" />
                  {__("Connecting...")}
                </>
              ) : (
                <>
                  <Calendar className="w-5 h-5 mr-2" />
                  {__("Connect Google Calendar")}
                </>
              )}
            </Button>
          )}
        </CardContent>
      </Card>

      {/* Sync Settings */}
      {settings?.connected && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <Settings className="w-5 h-5" />
              {__("Sync Settings")}
            </CardTitle>
            <CardDescription>
              {__("Configure what gets synced to your Google Calendar")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-6">
            <div className="space-y-4">
              <div className="flex items-center justify-between">
                <div className="flex-1">
                  <label className="font-medium text-gray-900 dark:text-white">
                    {__("Auto Sync")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400">
                    {__("Automatically sync new bookings and changes")}
                  </p>
                </div>
                <Switch
                  checked={settings.auto_sync}
                  onCheckedChange={(checked: boolean) =>
                    handleSettingChange("auto_sync", checked)
                  }
                />
              </div>

              <div className="flex items-center justify-between">
                <div className="flex-1">
                  <label className="font-medium text-gray-900 dark:text-white">
                    {__("Sync Bookings")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400">
                    {settings.combine_bookings !== undefined
                      ? __(
                          "Creates a calendar event for each booking. Turn on \"One event per departure\" below to get one event per departure instead, with its bookings listed in the description. Required by Sync All Bookings and Resync Everything.",
                        )
                      : __("Create calendar events for new bookings")}
                  </p>
                </div>
                <Switch
                  checked={settings.sync_bookings}
                  onCheckedChange={(checked: boolean) =>
                    handleSettingChange("sync_bookings", checked)
                  }
                />
              </div>

              {/* No "Sync Departures" switch: departures have never been
                  synced on their own (nothing calls the departure sync), so
                  the switch did nothing. A departure gets its calendar event
                  through "One event per departure" below. The setting stays
                  stored so nothing saved is lost. */}

              <div className="flex items-center justify-between">
                <div className="flex-1">
                  <label className="font-medium text-gray-900 dark:text-white">
                    {__("Send Invitations")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400">
                    {__("Send calendar invitations to customers")}
                  </p>
                </div>
                <Switch
                  checked={settings.send_invitations}
                  onCheckedChange={(checked: boolean) =>
                    handleSettingChange("send_invitations", checked)
                  }
                />
              </div>

              {/* Whether the customer goes on the event at all. Distinct from
                  "Send Invitations", which only governs the invite email:
                  an attendee still receives Google's own reminders and
                  cancellation notices.

                  Rendered only when Yatra Pro actually supports it. On an older
                  Pro the key is missing from the settings payload, and showing a
                  switch that silently saves nothing is worse than not showing
                  it at all. */}
              {settings.add_guests !== undefined && (
              <div className="flex items-center justify-between">
                <div className="flex-1 pr-4">
                  <label className="font-medium text-gray-900 dark:text-white">
                    {__("Add customers as guests")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400">
                    {__(
                      "Puts the customer's email on the calendar event. Turn this off to keep their address off the event entirely, so Google sends them no reminders or cancellation emails.",
                    )}
                  </p>
                </div>
                <Switch
                  checked={settings.add_guests}
                  onCheckedChange={(checked: boolean) =>
                    handleSettingChange("add_guests", checked)
                  }
                />
              </div>
              )}

              {/* One event per departure instead of one per booking.
                  Same Pro-support check as above. */}
              {settings.combine_bookings !== undefined && (
              <div className="flex items-center justify-between">
                <div className="flex-1 pr-4">
                  <label className="font-medium text-gray-900 dark:text-white">
                    {__("One event per departure")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400">
                    {__(
                      "Puts every booking on the same departure into a single calendar event, with each booking's details listed in the description. Customers are never added as guests on a shared event, so they cannot see each other's addresses.",
                    )}
                  </p>
                </div>
                <Switch
                  checked={settings.combine_bookings}
                  onCheckedChange={(checked: boolean) =>
                    handleSettingChange("combine_bookings", checked)
                  }
                />
              </div>
              )}

              {/* Time zone for calendar events, when the tours run somewhere
                  other than the site. Shown only by a Yatra Pro that stores it. */}
              {settings.timezone !== undefined && (
                <div className="pt-4 border-t border-gray-200 dark:border-gray-700">
                  <label
                    htmlFor="gc_timezone"
                    className="font-medium text-gray-900 dark:text-white"
                  >
                    {__("Calendar time zone")}
                  </label>
                  <p className="text-sm text-gray-600 dark:text-gray-400 mb-3">
                    {__(
                      "The time zone tour times are written in on calendar events — e.g. America/Los_Angeles for tours that run in Los Angeles. Daylight saving time is handled automatically. Leave it on the site time zone if your tours run where your site is. Changes apply to new events; run Resync Everything to update existing ones.",
                    )}
                  </p>
                  <select
                    id="gc_timezone"
                    value={settings.timezone}
                    onChange={(e) =>
                      handleSettingChange("timezone", e.target.value)
                    }
                    className="w-full max-w-md rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white"
                  >
                    <option value="">{__("Site time zone (default)")}</option>
                    {timeZoneIds.map((tz) => (
                      <option key={tz} value={tz}>
                        {tz}
                      </option>
                    ))}
                  </select>
                </div>
              )}

              {/* Reminders on the event. The backend already stored these; there
                  was simply no way to change them. */}
              <div className="pt-4 border-t border-gray-200 dark:border-gray-700">
                <label className="font-medium text-gray-900 dark:text-white">
                  {__("Event reminders")}
                </label>
                <p className="text-sm text-gray-600 dark:text-gray-400 mb-3">
                  {__(
                    "Email reminders added to each calendar event, counted in days before departure. Google allows up to 5.",
                  )}
                </p>
                <div className="flex gap-2 mb-2">
                  <input
                    type="number"
                    min="1"
                    step="1"
                    value={newReminderDay}
                    onChange={(e) => setNewReminderDay(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") {
                        e.preventDefault();
                        addReminderDay();
                      }
                    }}
                    placeholder={__("Days before")}
                    className="w-40 rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white"
                  />
                  <Button
                    type="button"
                    variant="outline"
                    onClick={addReminderDay}
                    disabled={
                      !newReminderDay ||
                      (settings.reminder_days?.length ?? 0) >= MAX_REMINDERS
                    }
                  >
                    {__("Add")}
                  </Button>
                </div>
                {reminderError && (
                  <p className="text-xs text-red-600 dark:text-red-400 mb-2">
                    {reminderError}
                  </p>
                )}
                <div className="flex flex-wrap gap-2">
                  {(settings.reminder_days ?? []).length === 0 ? (
                    <p className="text-sm text-gray-500 dark:text-gray-400">
                      {__("No reminders — Google will use your calendar's defaults.")}
                    </p>
                  ) : (
                    (settings.reminder_days ?? []).map((days) => (
                      <Badge
                        key={days}
                        variant="outline"
                        className="flex items-center gap-1"
                      >
                        {days === 1
                          ? __("1 day before")
                          : `${days} ${__("days before")}`}
                        <button
                          type="button"
                          onClick={() => removeReminderDay(days)}
                          className="ml-1 hover:text-red-500"
                          aria-label={__("Remove reminder")}
                        >
                          <X className="w-3 h-3" />
                        </button>
                      </Badge>
                    ))
                  )}
                </div>
              </div>
            </div>
          </CardContent>
        </Card>
      )}

      {/* Event text templates — shown only by a Yatra Pro that supports them. */}
      {settings && settings.event_details_template !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{__("Event text")}</CardTitle>
            <CardDescription>
              {__(
                "Write your own event title and details with variables, like an email template. Leave a field empty to keep the standard text. Changes apply to new events; run Resync Everything to update existing ones.",
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-5">
            <div>
              <label
                htmlFor="gc_tpl_title"
                className="font-medium text-gray-900 dark:text-white"
              >
                {__("Event title")}
              </label>
              <p className="text-sm text-gray-600 dark:text-gray-400 mb-2">
                {__("Used for an event per booking.")}
              </p>
              <input
                id="gc_tpl_title"
                type="text"
                value={templates.event_title_template}
                maxLength={300}
                onChange={(e) =>
                  setTemplates((t) => ({ ...t, event_title_template: e.target.value }))
                }
                placeholder="{{trip_name}} - {{customer_name}} ({{travelers_count}})"
                className="w-full rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white"
              />
            </div>

            <div>
              <label
                htmlFor="gc_tpl_departure_title"
                className="font-medium text-gray-900 dark:text-white"
              >
                {__("Departure event title")}
              </label>
              <p className="text-sm text-gray-600 dark:text-gray-400 mb-2">
                {__(
                  "Used with \"One event per departure\". Variables: {{trip_name}}, {{travel_date}}, {{bookings_count}}, {{travellers_count}}.",
                )}
              </p>
              <input
                id="gc_tpl_departure_title"
                type="text"
                value={templates.departure_title_template}
                maxLength={300}
                onChange={(e) =>
                  setTemplates((t) => ({
                    ...t,
                    departure_title_template: e.target.value,
                  }))
                }
                placeholder="{{trip_name}} – {{travellers_count}} pax"
                className="w-full rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white"
              />
            </div>

            <div>
              <label
                htmlFor="gc_tpl_details"
                className="font-medium text-gray-900 dark:text-white"
              >
                {__("Booking details")}
              </label>
              <p className="text-sm text-gray-600 dark:text-gray-400 mb-2">
                {__(
                  "The event description for an event per booking, and each booking's section in a departure event.",
                )}
              </p>
              <textarea
                id="gc_tpl_details"
                rows={8}
                value={templates.event_details_template}
                maxLength={4000}
                onChange={(e) =>
                  setTemplates((t) => ({
                    ...t,
                    event_details_template: e.target.value,
                  }))
                }
                placeholder={
                  "{{customer_name}} · {{travelers_count}} pax\n{{contact_phone}}\nWhatsApp: https://wa.me/{{guest_phone_digits}}\nSignal: https://signal.me/#p/+{{guest_phone_digits}}\nTelegram: https://t.me/+{{guest_phone_digits}}"
                }
                className="w-full rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm font-mono text-gray-900 dark:text-white"
              />
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-2">
                {__(
                  "Variables: the same as in booking emails — e.g. {{customer_name}}, {{customer_phone}}, {{customer_email}}, {{booking_reference}}, {{trip_name}}, {{travel_date}}, {{travelers_count}}, {{travelers_list}}, {{amount_due}}, {{special_requests}}, {{admin_url}}, and your booking-form answers ({{contact_…}}, {{emergency_…}}, {{lead_traveler_…}}).",
                )}
              </p>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                {__(
                  "{{guest_phone_digits}} is the guest's phone number as digits with the country code (e.g. 491512345678) — for links such as https://wa.me/{{guest_phone_digits}}. It stays empty when a number was saved without its country code, so a link never points at the wrong person. Whether a guest can be reached this way also depends on their own app settings.",
                )}
              </p>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                {__(
                  "Add |url to any variable to get it URL-encoded for use inside a link, e.g. https://www.google.com/maps/search/?api=1&query={{contact_pickup_address|url}}. Event details may also use links with their own text (<a href=\"…\">Open in Google Maps</a>), bold, italics and lists. Needs Yatra Pro 3.3.2 or later.",
                )}
              </p>
            </div>

            <div className="flex justify-end">
              <Button onClick={saveTemplates} disabled={savingTemplates}>
                {savingTemplates ? __("Saving…") : __("Save event text")}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {/* Documentation */}
      <Card>
        <CardHeader>
          <CardTitle>{__("Documentation")}</CardTitle>
          <CardDescription>
            {__("Learn more about Google Calendar integration")}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <a
            href="https://docs.wpyatra.com/modules/google-calendar"
            target="_blank"
            rel="noopener noreferrer"
            className="inline-flex items-center gap-2 text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300"
          >
            {__("View Documentation")}
            <ExternalLink className="w-4 h-4" />
          </a>
        </CardContent>
      </Card>
    </div>
  );
};

export default GoogleCalendar;
