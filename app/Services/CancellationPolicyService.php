<?php

declare(strict_types=1);

namespace Yatra\Services;

use Yatra\Repositories\PaymentRepository;

/**
 * Refund-by-days cancellation policy (3.3.5).
 *
 * The operator sets tiers in Settings → Booking, for example
 *   30 days or more before departure → 100 %
 *   14 days or more                  →  50 %
 *   anything later                   →   0 %
 * and Yatra shows them on the trip page and checkout, tells a customer who
 * asks to cancel what they would get back, and tells staff the refund the
 * policy allows on the booking screen.
 *
 * Nothing is refunded automatically: the figure is a quote, and staff still
 * cancel and refund the booking themselves (as before). With no tiers set
 * (the default) nothing changes anywhere.
 */
class CancellationPolicyService
{
    public const OPTION_KEY = 'cancellation_refund_tiers';

    /** At most this many tiers are kept. */
    private const MAX_TIERS = 10;

    /**
     * Clean a tiers list from the settings form: whole days 0–730, whole
     * percent 0–100, one tier per day count, longest notice first.
     *
     * @param mixed $value
     * @return array<int, array{days:int, percent:int}>
     */
    public static function sanitizeTiers($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $byDays = [];
        foreach ($value as $tier) {
            if (!is_array($tier) || !isset($tier['days'], $tier['percent'])) {
                continue;
            }
            if (!is_numeric($tier['days']) || !is_numeric($tier['percent'])) {
                continue;
            }
            $days = max(0, min(730, (int) $tier['days']));
            $percent = max(0, min(100, (int) round((float) $tier['percent'])));
            $byDays[$days] = ['days' => $days, 'percent' => $percent];
        }
        krsort($byDays, SORT_NUMERIC);

        return array_slice(array_values($byDays), 0, self::MAX_TIERS);
    }

    /**
     * The tiers that apply to a trip (site-wide setting; the
     * `yatra_cancellation_refund_tiers` filter can give a trip its own).
     *
     * @return array<int, array{days:int, percent:int}>
     */
    public static function tiers(int $tripId = 0): array
    {
        // Settings → save stores arrays pre-serialised; accept both forms like
        // every other settings reader.
        $raw = get_option('yatra_' . self::OPTION_KEY, []);
        if (is_string($raw) && is_serialized($raw)) {
            $raw = maybe_unserialize($raw);
        }
        $tiers = self::sanitizeTiers($raw);

        /**
         * Filters the refund tiers for one trip.
         *
         * @param array $tiers  [['days' => int, 'percent' => int], …], longest notice first.
         * @param int   $tripId 0 when no trip is known.
         */
        $filtered = apply_filters('yatra_cancellation_refund_tiers', $tiers, $tripId);

        return self::sanitizeTiers($filtered);
    }

    /**
     * Refund percent for a cancellation made $daysBefore whole days before
     * departure: the first tier whose notice is met; none met → 0.
     *
     * @param array<int, array{days:int, percent:int}> $tiers Longest notice first.
     */
    public static function percentFor(array $tiers, int $daysBefore): int
    {
        foreach ($tiers as $tier) {
            if ($daysBefore >= (int) $tier['days']) {
                return (int) $tier['percent'];
            }
        }

        return 0;
    }

    /**
     * Whole calendar days from today (site time) to the booking's start date.
     * Negative once the trip has started; null when the booking has no date.
     */
    public static function daysBeforeDeparture(object $booking, ?string $today = null): ?int
    {
        $date = (string) ($booking->start_date ?? '');
        if ($date === '' || $date === '0000-00-00') {
            $date = (string) ($booking->travel_date ?? '');
        }
        $date = substr($date, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date === '0000-00-00') {
            return null;
        }
        $today = $today ?? current_time('Y-m-d');
        $start = date_create_immutable($date . ' 00:00:00', new \DateTimeZone('UTC'));
        $now = date_create_immutable(substr($today, 0, 10) . ' 00:00:00', new \DateTimeZone('UTC'));
        if (!$start || !$now) {
            return null;
        }

        return (int) round(($start->getTimestamp() - $now->getTimestamp()) / DAY_IN_SECONDS);
    }

    /**
     * What the policy would refund if the booking were cancelled today.
     * Null when no tiers are set or the booking has no date.
     *
     * @return array{days_before:int, percent:int, paid:float, already_refunded:float, amount:float, currency:string, started:bool}|null
     */
    public static function quote(object $booking, ?string $today = null): ?array
    {
        $tiers = self::tiers((int) ($booking->trip_id ?? 0));
        if (empty($tiers)) {
            return null;
        }
        $days = self::daysBeforeDeparture($booking, $today);
        if ($days === null) {
            return null;
        }
        $started = $days < 0;
        $percent = $started ? 0 : self::percentFor($tiers, $days);

        $paid = 0.0;
        $refunded = 0.0;
        $bookingId = (int) ($booking->id ?? 0);
        if ($bookingId > 0) {
            $totals = (new PaymentRepository())->getBookingPaymentTotals($bookingId);
            $paid = (float) ($totals['successful'] ?? 0);
            $refunded = (float) ($totals['refunded'] ?? 0);
        }
        $amount = max(0.0, round($paid * $percent / 100, 2) - $refunded);

        $quote = [
            'days_before' => $days,
            'percent' => $percent,
            'paid' => round($paid, 2),
            'already_refunded' => round($refunded, 2),
            'amount' => round($amount, 2),
            'currency' => (string) ($booking->currency ?? ''),
            'started' => $started,
        ];

        /**
         * Filters the refund the cancellation policy allows for a booking today.
         *
         * @param array  $quote   See CancellationPolicyService::quote().
         * @param object $booking
         * @param array  $tiers
         */
        $filtered = apply_filters('yatra_cancellation_refund_quote', $quote, $booking, $tiers);

        return is_array($filtered) ? $filtered : $quote;
    }

    /**
     * The tiers as plain sentences, longest notice first, e.g.
     * "30 days or more before departure: full refund",
     * "14 to 29 days before departure: 50% refund",
     * "Less than 14 days before departure: no refund".
     *
     * @param array<int, array{days:int, percent:int}> $tiers
     * @return string[]
     */
    public static function describe(array $tiers): array
    {
        $tiers = self::sanitizeTiers($tiers);
        if (empty($tiers)) {
            return [];
        }
        $lines = [];
        $upper = null; // Notice (days) of the previous, longer tier.
        foreach ($tiers as $tier) {
            $days = (int) $tier['days'];
            $refund = self::refundPhrase((int) $tier['percent']);
            if ($upper === null) {
                $when = $days === 0
                    ? __('Up to the day of departure', 'yatra')
                    /* translators: %d: number of days */
                    : sprintf(_n('%d day or more before departure', '%d days or more before departure', $days, 'yatra'), $days);
            } elseif ($upper - 1 === $days) {
                $when = $days === 0
                    ? __('On the day of departure', 'yatra')
                    /* translators: %d: number of days */
                    : sprintf(_n('%d day before departure', '%d days before departure', $days, 'yatra'), $days);
            } else {
                $when = $days === 0
                    /* translators: %d: number of days */
                    ? sprintf(_n('Less than %d day before departure', 'Less than %d days before departure', $upper, 'yatra'), $upper)
                    /* translators: 1: fewer days, 2: more days */
                    : sprintf(__('%1$d to %2$d days before departure', 'yatra'), $days, $upper - 1);
            }
            /* translators: 1: when (e.g. "30 days or more before departure"), 2: refund (e.g. "full refund") */
            $lines[] = sprintf(__('%1$s: %2$s', 'yatra'), $when, $refund);
            $upper = $days;
        }
        $last = end($tiers);
        if ((int) $last['days'] > 0) {
            $days = (int) $last['days'];
            /* translators: 1: when, 2: refund */
            $lines[] = sprintf(
                __('%1$s: %2$s', 'yatra'),
                /* translators: %d: number of days */
                sprintf(_n('Less than %d day before departure', 'Less than %d days before departure', $days, 'yatra'), $days),
                self::refundPhrase(0)
            );
        }

        return $lines;
    }

    /**
     * One short line for trust badges, e.g. "Free cancellation up to 30 days
     * before departure". Null when the trip has no tiers.
     */
    public static function headline(int $tripId): ?string
    {
        $tiers = self::tiers($tripId);
        if (empty($tiers)) {
            return null;
        }
        $top = $tiers[0];
        $days = (int) $top['days'];
        $percent = (int) $top['percent'];
        if ($percent >= 100) {
            return $days > 0
                /* translators: %d: number of days */
                ? sprintf(_n('Free cancellation up to %d day before departure', 'Free cancellation up to %d days before departure', $days, 'yatra'), $days)
                : __('Free cancellation up to the day of departure', 'yatra');
        }
        if ($percent > 0) {
            return $days > 0
                /* translators: 1: refund percent, 2: number of days */
                ? sprintf(_n('%1$d%% refund up to %2$d day before departure', '%1$d%% refund up to %2$d days before departure', $days, 'yatra'), $percent, $days)
                /* translators: %d: refund percent */
                : sprintf(__('%d%% refund up to the day of departure', 'yatra'), $percent);
        }

        return __('Non-refundable', 'yatra');
    }

    /**
     * The tiers as an escaped HTML list (empty string when none).
     */
    public static function listHtml(int $tripId, string $class = 'yatra-refund-tiers'): string
    {
        $lines = self::describe(self::tiers($tripId));
        if (empty($lines)) {
            return '';
        }
        $html = '<ul class="' . esc_attr($class) . '">';
        foreach ($lines as $line) {
            $html .= '<li>' . esc_html($line) . '</li>';
        }

        return $html . '</ul>';
    }

    private static function refundPhrase(int $percent): string
    {
        if ($percent >= 100) {
            return __('full refund', 'yatra');
        }
        if ($percent <= 0) {
            return __('no refund', 'yatra');
        }

        /* translators: %d: refund percent */
        return sprintf(__('%d%% refund', 'yatra'), $percent);
    }
}
