/**
 * Top-bar pointer to Tourtify, the hosted booking website by the team behind
 * Yatra (3.3.5).
 *
 * The old "Cloud · New" pill went straight to tourtify.com and told operators
 * nothing. This opens a short panel first, in the operator's terms: who it is
 * for (people who don't want to run WordPress), what changes, and the free
 * trial. No prices are hard-coded here, so the plugin can't show stale ones.
 * Hidden on white-labelled dashboards (the caller checks). Otherwise the
 * button always looks the same: closing the panel ("Not now", ×, Escape or a
 * click outside) only closes it and never hides or shrinks the button.
 */
import React, { useEffect, useRef, useState } from "react";
import { Cloud, Check, X } from "lucide-react";
import { __, _n, sprintf } from "../../lib/i18n";

const UTM = "utm_source=yatra-plugin&utm_medium=admin-header&utm_campaign=yatra-cloud";

/**
 * `inline` (the phone menu drawer): the panel opens below the button inside
 * the drawer instead of as a dropdown, so it is never cut off on a narrow
 * screen.
 */
const TourtifyPromo: React.FC<{ placement?: "dropdown" | "inline" }> = ({ placement = "dropdown" }) => {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", onDown);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onDown);
      document.removeEventListener("keydown", onKey);
    };
  }, [open]);

  const points = [
    __("No hosting, updates, backups or plugin conflicts to look after", "yatra"),
    __("Your own booking website with live availability, deposits and balance reminders", "yatra"),
    __("0% commission on bookings, one flat monthly price", "yatra"),
    // Honest on purpose: Tourtify's WordPress importer reads WP Travel Engine
    // trips, pages, posts and photos, not Yatra's own tables yet, so for a
    // Yatra site the move is the team's job (its paid move service).
    __("Switching is looked after: the Tourtify team can move your trips, pages and photos for you", "yatra"),
  ];

  return (
    <div className="relative" ref={ref}>
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        aria-haspopup="dialog"
        className={`${placement === "inline" ? "w-full flex" : "inline-flex"} items-center gap-2 px-3 py-1.5 text-sm font-medium text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-950/40 ring-1 ring-blue-200 dark:ring-blue-800 hover:bg-blue-100 dark:hover:bg-blue-900/50 rounded-lg transition-colors`}
        data-testid={placement === "inline" ? "tourtify-promo-inline" : "tourtify-promo"}
      >
        <Cloud className="w-4 h-4 shrink-0" aria-hidden />
        {__("Hosted version", "yatra")}
      </button>
      {open && (
        <div
          role="dialog"
          aria-label={__("Tourtify, the hosted version", "yatra")}
          className={`${placement === "inline" ? "relative mt-2 w-full" : "absolute right-0 top-11 z-50 w-80"} rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 shadow-xl p-4 text-left`}
          data-testid={placement === "inline" ? "tourtify-promo-panel-inline" : "tourtify-promo-panel"}
        >
          <div className="flex items-start justify-between gap-2">
            <div>
              <p className="text-sm font-semibold text-gray-900 dark:text-white">
                {__("Rather not manage WordPress?", "yatra")}
              </p>
              <p className="text-xs text-gray-600 dark:text-gray-300 mt-1">
                {__(
                  "Tourtify is a hosted booking website for tour operators, made by the team behind Yatra. You run your trips; we run the website.",
                  "yatra",
                )}
              </p>
            </div>
            <button
              type="button"
              onClick={() => setOpen(false)}
              aria-label={__("Close", "yatra")}
              className="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
            >
              <X className="w-4 h-4" />
            </button>
          </div>
          <ul className="mt-3 space-y-1.5">
            {points.map((p) => (
              <li key={p} className="flex gap-2 text-xs text-gray-700 dark:text-gray-200">
                <Check className="w-3.5 h-3.5 mt-0.5 shrink-0 text-green-600" aria-hidden />
                <span>{p}</span>
              </li>
            ))}
          </ul>
          <p className="mt-3 text-xs text-gray-500 dark:text-gray-400">
            {__(
              "Happy with WordPress? Keep using Yatra: nothing changes here.",
              "yatra",
            )}
          </p>
          <div className="mt-3 flex flex-wrap items-center gap-2">
            <a
              href={`https://app.tourtify.com/register?${UTM}&utm_content=header-trial`}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center px-3 py-2 rounded-md bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700"
              data-testid="tourtify-promo-trial"
            >
              {__("Try free for 30 days", "yatra")}
            </a>
            <a
              href={`https://tripnep.io/?${UTM}&utm_content=header-demo`}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center px-3 py-2 rounded-md border border-gray-300 dark:border-gray-600 text-xs font-medium text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700"
            >
              {__("See a live site", "yatra")}
            </a>
            <a
              href={`https://tourtify.com/switch-to-tourtify/?${UTM}&utm_content=header-switch`}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs text-blue-600 dark:text-blue-400 hover:underline"
              data-testid="tourtify-promo-switch"
            >
              {__("How switching works", "yatra")}
            </a>
            <a
              href={`https://tourtify.com/pricing/?${UTM}&utm_content=header-pricing`}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs text-blue-600 dark:text-blue-400 hover:underline"
            >
              {__("Pricing", "yatra")}
            </a>
          </div>
          <div className="mt-3 flex items-center justify-between text-[11px] text-gray-400">
            <span>{__("No card needed for the trial.", "yatra")}</span>
            <button type="button" onClick={() => setOpen(false)} className="hover:underline" data-testid="tourtify-promo-hide">
              {__("Not now", "yatra")}
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

/**
 * A hosting problem the operator can see right now (System Status: failed or
 * warning requirements, no HTTPS; Cron Jobs: WP-Cron off or Yatra jobs late),
 * said plainly as a job for the hosting company, with the hosted version as
 * the way to stop worrying about it. Shown only when there is something to
 * fix. "Not now" closes the card on that screen only; it shows again on the
 * next visit while the problem is still there. Nothing is stored. `message` and `utmContent` let each screen say
 * what is wrong there; without them it is the System Status wording.
 */
export const TourtifyHostingHint: React.FC<{
  problems: number;
  message?: string;
  utmContent?: string;
}> = ({ problems, message, utmContent = "system-status" }) => {
  const [hidden, setHidden] = useState(false);
  if (hidden || problems <= 0) return null;
  // Closes the card on this screen only: like the top-bar button, it is back
  // next time while the problem is still there.
  const notNow = () => setHidden(true);
  return (
    <div
      className="rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30 p-4 flex flex-col sm:flex-row sm:items-center gap-3"
      data-testid="tourtify-hosting-hint"
    >
      <Cloud className="w-5 h-5 text-blue-600 shrink-0" aria-hidden />
      <div className="flex-1 text-sm">
        <p className="font-medium text-gray-900 dark:text-white">
          {message || sprintf(
            // translators: %d: number of server settings with a problem.
            _n(
              "%d server setting below needs attention: usually a job for your hosting company.",
              "%d server settings below need attention: usually a job for your hosting company.",
              problems,
              "yatra",
            ),
            problems,
          )}
        </p>
        <p className="text-xs text-gray-600 dark:text-gray-300 mt-0.5">
          {__(
            "Rather not deal with servers? Tourtify, the hosted version by the team behind Yatra, looks after hosting, HTTPS, scheduled jobs, updates and backups for you.",
            "yatra",
          )}
        </p>
      </div>
      <div className="flex items-center gap-3 shrink-0">
        <a
          href={`https://tourtify.com/?${UTM}&utm_content=${encodeURIComponent(utmContent)}`}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center px-3 py-2 rounded-md bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700"
        >
          {__("See the hosted version", "yatra")}
        </a>
        <button type="button" onClick={notNow} className="text-xs text-gray-500 hover:underline">
          {__("Not now", "yatra")}
        </button>
      </div>
    </div>
  );
};

export default TourtifyPromo;
