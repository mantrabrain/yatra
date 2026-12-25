<?php

declare(strict_types=1);

namespace Yatra\Services;

use Yatra\Repositories\BookingActivityRepository;
use Yatra\Repositories\BookingRepository;

/**
 * Departure-day check-in (3.3.5).
 *
 * Staff mark a booking as arrived from the departure screen (on a phone at
 * the meeting point). The check-in is kept in the booking's `meta` JSON
 * (`checked_in` => ['at' => site time, 'by' => user id]); no schema change.
 *
 * The long-standing `yatra_booking_can_check_in` filter decides whether a
 * booking may be checked in (Yatra Pro's Trip Consent says no while consent
 * forms are unsigned); staff can still check in anyway with `force`.
 */
class CheckInService
{
    /** Statuses that can be checked in. */
    private const ALLOWED_STATUSES = ['confirmed', 'completed', 'pending', 'processing', 'on_hold'];

    /** @return array{at:string, by:int, by_name:string}|null */
    public static function status(object $booking): ?array
    {
        $meta = self::meta($booking);
        if (empty($meta['checked_in']) || !is_array($meta['checked_in']) || empty($meta['checked_in']['at'])) {
            return null;
        }
        $by = (int) ($meta['checked_in']['by'] ?? 0);
        $user = $by > 0 ? get_userdata($by) : false;

        return [
            'at' => (string) $meta['checked_in']['at'],
            'by' => $by,
            'by_name' => $user ? (string) $user->display_name : '',
        ];
    }

    /**
     * Check a booking in (or undo it).
     *
     * @return array{success:bool, code:string, message:string, checked_in:array|null}
     */
    public function setCheckedIn(int $bookingId, bool $checkedIn, int $userId, bool $force = false): array
    {
        $repo = new BookingRepository();
        $booking = $repo->find($bookingId);
        if (!$booking) {
            return self::result(false, 'not_found', __('Booking not found.', 'yatra'), null);
        }
        $current = self::status($booking);

        if ($checkedIn) {
            if ($current !== null) {
                return self::result(true, 'already', __('Already checked in.', 'yatra'), $current);
            }
            if (!in_array((string) ($booking->status ?? ''), self::ALLOWED_STATUSES, true)) {
                return self::result(false, 'status', __('Only active bookings can be checked in.', 'yatra'), null);
            }
            /**
             * Filters whether a booking may be checked in (for example Trip
             * Consent: all consent forms signed).
             *
             * @param bool $canCheckIn
             * @param int  $bookingId
             */
            $allowed = (bool) apply_filters('yatra_booking_can_check_in', true, $bookingId);
            if (!$allowed && !$force) {
                return self::result(
                    false,
                    'blocked',
                    __('This booking is not ready for check-in (for example, consent forms are not all signed). You can check it in anyway.', 'yatra'),
                    null
                );
            }
        } elseif ($current === null) {
            return self::result(true, 'not_checked_in', __('Not checked in.', 'yatra'), null);
        }

        // Re-read just before writing so a meta change made since (a customer
        // request, an OTA update) is kept; never overwrite meta we cannot read.
        $latest = $repo->find($bookingId) ?: $booking;
        $raw = $latest->meta ?? null;
        if (is_string($raw) && trim($raw) !== '' && !is_array(json_decode($raw, true))) {
            return self::result(false, 'save_failed', __('The check-in could not be saved: this booking has extra data Yatra cannot read. Please add a note on the booking instead.', 'yatra'), $current);
        }
        $meta = self::meta($latest);
        if ($checkedIn) {
            $meta['checked_in'] = ['at' => current_time('mysql'), 'by' => $userId];
        } else {
            unset($meta['checked_in']);
        }
        if (!$repo->update($bookingId, ['meta' => wp_json_encode($meta)])) {
            return self::result(false, 'save_failed', __('The check-in could not be saved. Please try again.', 'yatra'), $current);
        }

        $activity = new BookingActivityRepository();
        $user = get_userdata($userId);
        $name = $user ? (string) $user->display_name : '';
        if ($checkedIn) {
            $message = $name !== ''
                /* translators: %s: staff member name */
                ? sprintf(__('Checked in by %s', 'yatra'), $name)
                : __('Checked in', 'yatra');
            if (!$allowed) {
                $message .= ' ' . __('(not all check-in requirements were met)', 'yatra');
            }
        } else {
            $message = $name !== ''
                /* translators: %s: staff member name */
                ? sprintf(__('Check-in undone by %s', 'yatra'), $name)
                : __('Check-in undone', 'yatra');
        }
        $activity->add($bookingId, 'checked_in', $message, ['checked_in' => $checkedIn, 'forced' => $checkedIn && !$allowed], $userId);

        /**
         * Fires after a booking is checked in or the check-in is undone.
         *
         * @param int  $bookingId
         * @param bool $checkedIn
         * @param int  $userId
         */
        do_action('yatra_booking_checked_in', $bookingId, $checkedIn, $userId);

        $fresh = $repo->find($bookingId);

        return self::result(
            true,
            $checkedIn ? 'checked_in' : 'undone',
            $checkedIn ? __('Checked in.', 'yatra') : __('Check-in undone.', 'yatra'),
            $fresh ? self::status($fresh) : null
        );
    }

    /** @return array<string, mixed> */
    private static function meta(object $booking): array
    {
        $raw = $booking->meta ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /** @return array{success:bool, code:string, message:string, checked_in:array|null} */
    private static function result(bool $ok, string $code, string $message, ?array $checkedIn): array
    {
        return ['success' => $ok, 'code' => $code, 'message' => $message, 'checked_in' => $checkedIn];
    }
}
