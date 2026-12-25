<?php
/**
 * Booking Content Partial
 * 
 * Main booking form and sidebar content - used by both:
 * - booking.php (with header/footer)
 * - shortcode (without header/footer)
 * 
 * @package Yatra
 * 
 * Expected variables from parent:
 * - $booking (global object)
 * - $trip
 * - $travel_date
 * - $total_travelers
 * - $deposit_required
 * - $deposit_percentage
 * - $partial_payment
 * - $partial_payment_percentage
 * - $enabled_gateways
 * - $is_remaining_payment
 * - $remaining_amount
 * - $existing_booking_id
 * - $booking_reference
 */

if (!defined('ABSPATH')) {
    exit;
}

// Prepare variables for form fields partial
$trip_id = $trip->id;
$trip_slug = $trip->slug ?? '';
$is_remaining_payment = !empty($booking->is_remaining_payment);
$remaining_amount = isset($booking->remaining_amount) ? (float) $booking->remaining_amount : null;
// A payment link may ask for part of the balance: show both amounts.
$is_payment_link = $is_remaining_payment && !empty($booking->is_payment_link);
$balance_due = $is_payment_link && isset($booking->balance_due) ? (float) $booking->balance_due : $remaining_amount;
$existing_booking_id = $booking->existing_booking_id ?? 0;
$booking_reference = $booking->booking_reference ?? '';
$amount_paid = isset($booking->amount_paid) ? (float) $booking->amount_paid : null;
$total_amount = isset($booking->total_amount) ? (float) $booking->total_amount : null;

// Check if login is required
$require_login = \Yatra\Services\SettingsService::get('require_login', false);
$allow_guest_checkout = \Yatra\Services\SettingsService::get('allow_guest_checkout', true);
$needs_authentication = !is_user_logged_in() && ($require_login || !$allow_guest_checkout);

// Get group discount from booking object (calculated in AppServiceProvider)
$group_discount = $booking->group_discount ?? null;
$group_discount_amount = $group_discount['amount'] ?? 0;
$group_discount_code = $group_discount['code'] ?? null;
$group_discount_label = $group_discount['label'] ?? __('Group Discount', 'yatra');

// Get pre-calculated pricing from booking object (calculated in BookingPageHandler)
$pricing_calculation = $booking->pricing_calculation ?? [
    'base_amount' => 0,
    'gross_total' => 0,
    'final_total' => 0,
    'amount_due' => 0,
    'tax_calculation' => ['tax_breakdown' => [], 'total_tax_amount' => 0],
];

$tax_calculation = $pricing_calculation['tax_calculation'] ?? ['tax_breakdown' => [], 'total_tax_amount' => 0];

// Use pre-calculated amounts
$summary_total_amount = $is_remaining_payment && !empty($total_amount)
    ? (float) $total_amount
    : ($pricing_calculation['final_total'] ?? 0);
$summary_due_amount = $is_remaining_payment && $remaining_amount !== null
    ? (float) $remaining_amount
    : ($pricing_calculation['amount_due'] ?? $pricing_calculation['final_total'] ?? 0);
/**
 * Amount of other bookings paid together with this checkout (Yatra Pro's
 * multi-trip cart), added to the amount on the pay button.
 *
 * @param float $amount  0 for a normal checkout.
 * @param array $session The booking session.
 * @since 3.2.0
 */
$linked_checkout_amount = $is_remaining_payment ? 0.0 : max(0.0, (float) apply_filters('yatra_checkout_linked_amount', 0.0, function_exists('yatra_get_booking_session') ? (array) yatra_get_booking_session() : []));
?>

<div class="yatra-booking-page">
    <div class="yatra-booking-container">
        <div class="yatra-booking-layout">
            <!-- Left Side: Auth Form or Booking Form -->
            <div class="yatra-booking-main">
                <?php if ($needs_authentication) : ?>
                    <!-- Show Login/Registration Form -->
                    <div class="yatra-booking-header">
                        <h1><?php esc_html_e('Login Required', 'yatra'); ?></h1>
                        <p class="yatra-booking-subtitle"><?php esc_html_e('Please login or create an account to continue with your booking', 'yatra'); ?></p>
                    </div>

                    <?php 
                    // Include the authentication form partial
                    include YATRA_PLUGIN_PATH . 'templates/partials/booking-auth.php'; 
                    ?>
                <?php else : ?>
                    <!-- Show Booking Form -->
                    <div class="yatra-booking-header">
                        <h1>
                            <?php
                            if ($is_payment_link && $balance_due !== null && $remaining_amount !== null && $remaining_amount < $balance_due - 0.009) {
                                esc_html_e('Make a Payment', 'yatra');
                            } elseif (!empty($booking->is_remaining_payment)) {
                                esc_html_e('Pay Remaining Balance', 'yatra');
                            } else {
                                esc_html_e('Complete Your Booking', 'yatra');
                            }
                            ?>
                        </h1>
                        <p class="yatra-booking-subtitle">
                            <?php
                            $reference_label = $booking_reference ? '#' . $booking_reference : '';

                            if ($is_payment_link && $balance_due !== null && $remaining_amount !== null && $remaining_amount < $balance_due - 0.009) {
                                echo esc_html(
                                    sprintf(
                                        /* translators: 1: amount requested now, 2: whole balance due, 3: booking reference */
                                        __('You are paying %1$s of the %2$s balance for Booking %3$s.', 'yatra'),
                                        yatra_format_price((float) $remaining_amount, null, false),
                                        yatra_format_price((float) $balance_due, null, false),
                                        $reference_label ?: __('(unknown reference)', 'yatra')
                                    )
                                );
                            } elseif ($is_remaining_payment) {
                                echo esc_html(
                                    sprintf(
                                        /* translators: %s booking reference */
                                        __('You are paying the remaining balance for Booking %s.', 'yatra'),
                                        $reference_label ?: __('(unknown reference)', 'yatra')
                                    )
                                );
                            } else {
                                esc_html_e('Please fill in your details to complete the booking', 'yatra');
                            }
                            ?>
                        </p>
                        <?php if ($is_remaining_payment && !empty($remaining_amount)) : ?>
                            <div class="yatra-remaining-banner">
                                <strong><?php esc_html_e('Amount Due Now', 'yatra'); ?>:</strong>
                                <span><?php echo esc_html(yatra_format_price((float) $remaining_amount, null, false)); ?></span>
                                <?php if ($amount_paid !== null) : ?>
                                    <small>
                                        <?php
                                        printf(
                                            /* translators: %s formatted amount */
                                            esc_html__('Amount already paid: %s', 'yatra'),
                                            yatra_format_price((float) $amount_paid, null, false)
                                        );
                                        ?>
                                    </small>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php
                    /**
                     * Show the step indicator above the checkout form (3.3).
                     *
                     * @since 3.3.0
                     */
                    if (!$is_remaining_payment && apply_filters('yatra_checkout_show_progress', true)) : ?>
                    <ol class="yatra-checkout-progress" aria-label="<?php esc_attr_e('Booking steps', 'yatra'); ?>" style="display:flex;gap:8px;list-style:none;margin:0 0 20px;padding:0;flex-wrap:wrap;font-size:0.85rem;">
                        <?php
                        $yatra_steps = [
                            ['trip', __('Trip & date', 'yatra')],
                            ['details', __('Your details', 'yatra')],
                            ['payment', __('Payment', 'yatra')],
                            ['done', __('Confirmation', 'yatra')],
                        ];
                        foreach ($yatra_steps as $yatra_n => $yatra_step) : ?>
                            <li class="yatra-checkout-step<?php echo $yatra_n === 0 ? ' is-done' : ($yatra_n === 1 ? ' is-current' : ''); ?>" data-step="<?php echo esc_attr($yatra_step[0]); ?>"<?php echo $yatra_n === 1 ? ' aria-current="step"' : ''; ?> style="flex:1 1 0;min-width:110px;display:flex;align-items:center;gap:6px;padding:8px 10px;border-radius:8px;background:#f3f4f6;color:#4b5563;">
                                <span class="yatra-checkout-step-num" aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:#fff;font-weight:600;font-size:0.75rem;"><?php echo $yatra_n === 0 ? '&#10003;' : (int) ($yatra_n + 1); ?></span>
                                <span><?php echo esc_html($yatra_step[1]); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <style>
                        .yatra-checkout-step.is-current{background:var(--yatra-primary,#3b82f6)!important;color:#fff!important}
                        .yatra-checkout-step.is-current .yatra-checkout-step-num{color:var(--yatra-primary,#3b82f6)}
                        .yatra-checkout-step.is-done{background:#ecfdf5!important;color:#065f46!important}
                        @media (max-width:600px){.yatra-checkout-step{min-width:calc(50% - 8px)!important}}
                    </style>
                    <script>
                    (function () {
                        function init() {
                            var bar = document.querySelector('.yatra-checkout-progress');
                            var pay = document.querySelector('input[name="payment_gateway"]');
                            if (!bar || !pay || !('IntersectionObserver' in window)) { return; }
                            var paySection = pay.closest('.yatra-booking-section');
                            var steps = bar.querySelectorAll('.yatra-checkout-step');
                            function mark(current) {
                                steps.forEach(function (li, i) {
                                    li.classList.toggle('is-current', i === current);
                                    li.classList.toggle('is-done', i < current);
                                    if (i === current) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
                                    var num = li.querySelector('.yatra-checkout-step-num');
                                    if (num) { num.textContent = i < current ? '\u2713' : String(i + 1); }
                                });
                            }
                            if (paySection) {
                                new IntersectionObserver(function (entries) {
                                    entries.forEach(function (e) {
                                        if (e.isIntersecting) { mark(2); }
                                        else if (e.boundingClientRect.top > 0) { mark(1); }
                                    });
                                }, { threshold: 0.25 }).observe(paySection);
                            }
                            document.addEventListener('change', function (e) {
                                var t = e.target || {};
                                if (t.name === 'payment_gateway') { mark(2); }
                            });
                        }
                        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
                    })();
                    </script>
                    <?php endif; ?>

                    <!-- Booking Form -->
                    <form
                        class="yatra-booking-form"
                        id="yatra-booking-form"
                        data-payment-due="<?php echo esc_attr($summary_due_amount); ?>"
                        data-linked-amount="<?php echo esc_attr((string) $linked_checkout_amount); ?>"
                        data-is-remaining-payment="<?php echo esc_attr($is_remaining_payment ? 'yes' : 'no'); ?>"
                    >
                        <?php 
                        // Pass pricing type info to form fields partial
                        // Prefer booking pricing data, fallback to trip definition
                        $trip_pricing_mode = \Yatra\Services\TripPricingService::resolvePricingType($trip);
                        $pricing_type = !empty($booking->pricing_type) ? $booking->pricing_type : ($trip->pricing_type ?? 'regular');
                        $price_types = !empty($booking->price_types) ? $booking->price_types : ($trip->price_types ?? []);
                        if ($trip_pricing_mode === 'regular' && empty($booking->price_types)) {
                            $pricing_type = 'regular';
                            $price_types = [];
                        }
                        if (empty($pricing_type) && !empty($price_types)) {
                            $pricing_type = 'traveler_based';
                        }
                        // Do not override explicit regular trip pricing with orphan trip_price_types rows
                        if (empty($price_types) && !empty($trip->price_types) && $trip_pricing_mode === 'traveler_based') {
                            $price_types = $trip->price_types;
                            if (empty($pricing_type) || $pricing_type === 'regular') {
                                $pricing_type = 'traveler_based';
                            }
                        }
                        $traveler_counts = $booking->traveler_counts ?? [];

                        // Include shared booking form fields
                        include YATRA_PLUGIN_PATH . 'templates/partials/booking-form-fields.php';
                        ?>

                    <!-- Submit Button -->
                    <div class="yatra-booking-actions">
                        <button type="submit" class="yatra-booking-pay-btn" id="yatra-submit-booking">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="CurrentColor" stroke-width="2">
                                <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
                                <line x1="1" y1="10" x2="23" y2="10"></line>
                            </svg>
                            <span id="pay-button-text"><?php echo $is_remaining_payment ? esc_html__('Pay Balance', 'yatra') : esc_html__('Complete Booking', 'yatra'); ?></span>
                            <span id="pay-amount"><?php echo esc_html(yatra_format_price((float) ($summary_due_amount ?? 0) + $linked_checkout_amount, null, false)); ?></span>
                        </button>
                        <a href="<?php echo esc_url(yatra_get_trip_permalink($trip)); ?>" class="yatra-booking-cancel-btn">
                            <?php esc_html_e('Cancel', 'yatra'); ?>
                        </a>
                    </div>
                    <div class="yatra-booking-form-errors" id="yatra-booking-form-errors" aria-live="polite"></div>
                    
                    <input type="hidden" name="trip_price" value="<?php echo esc_attr($trip->price); ?>">
                    <input type="hidden" name="currency" value="<?php echo esc_attr(\Yatra\Services\SettingsService::getCurrency()); ?>">
                    <?php wp_nonce_field('yatra_booking_nonce', 'yatra_booking_nonce'); ?>
                </form>
                <?php endif; ?>
            </div>

            <!-- Right Side: Booking Summary -->
            <div class="yatra-booking-sidebar">

                <?php if ($is_remaining_payment) : ?>
                <!-- Simplified Remaining Payment Sidebar -->
                <div class="yatra-booking-summary yatra-remaining-summary" data-summary-total="<?php echo esc_attr($summary_total_amount); ?>" data-summary-due="<?php echo esc_attr($summary_due_amount); ?>" data-is-remaining="yes">
                    <h3><?php esc_html_e('Payment Summary', 'yatra'); ?></h3>
                    
                    <!-- Booking Reference -->
                    <div class="yatra-remaining-reference">
                        <div class="yatra-reference-badge">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                <polyline points="14 2 14 8 20 8"></polyline>
                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                <line x1="16" y1="17" x2="8" y2="17"></line>
                            </svg>
                            <span><?php esc_html_e('Booking Reference', 'yatra'); ?></span>
                        </div>
                        <strong class="yatra-reference-value">#<?php echo esc_html($booking_reference); ?></strong>
                    </div>

                    <!-- Trip Info Card -->
                    <div class="yatra-remaining-trip-card">
                        <div class="yatra-remaining-trip-image">
                            <img src="<?php echo esc_url($trip->featured_image ?? ''); ?>" alt="<?php echo esc_attr($trip->title ?? ''); ?>">
                        </div>
                        <div class="yatra-remaining-trip-info">
                            <h4><?php echo esc_html($trip->title); ?></h4>
                            <div class="yatra-remaining-trip-meta">
                                <span>
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                        <line x1="16" y1="2" x2="16" y2="6"></line>
                                        <line x1="8" y1="2" x2="8" y2="6"></line>
                                        <line x1="3" y1="10" x2="21" y2="10"></line>
                                    </svg>
                                    <?php echo esc_html(mysql2date(get_option('date_format'), (string) $travel_date)); ?>
                                </span>
                                <span>
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                        <circle cx="9" cy="7" r="4"></circle>
                                    </svg>
                                    <?php echo esc_html($total_travelers . ' ' . _n('traveler', 'travelers', $total_travelers, 'yatra')); ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Payment Breakdown -->
                    <div class="yatra-remaining-breakdown">
                        <div class="yatra-remaining-row">
                            <span><?php esc_html_e('Original Booking Total', 'yatra'); ?></span>
                            <span><?php echo esc_html(yatra_format_price((float) ($total_amount ?? 0), null, false)); ?></span>
                        </div>
                        <div class="yatra-remaining-row yatra-remaining-paid">
                            <span>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                                <?php esc_html_e('Amount Already Paid', 'yatra'); ?>
                            </span>
                            <span class="yatra-paid-amount"><?php echo esc_html(yatra_format_price((float) ($amount_paid ?? 0), null, false)); ?></span>
                        </div>
                        <div class="yatra-remaining-row yatra-remaining-due">
                            <span><strong><?php esc_html_e('Remaining Balance', 'yatra'); ?></strong></span>
                            <span class="yatra-due-amount"><strong><?php echo esc_html(yatra_format_price((float) ($balance_due ?? 0), null, false)); ?></strong></span>
                        </div>
                    </div>

                    <!-- Due Now Highlight -->
                    <div class="yatra-remaining-due-now">
                        <div class="yatra-due-now-label">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
                                <line x1="1" y1="10" x2="23" y2="10"></line>
                            </svg>
                            <?php esc_html_e('Amount Due Now', 'yatra'); ?>
                        </div>
                        <div class="yatra-due-now-amount" id="summary-due">
                            <?php echo esc_html(yatra_format_price((float) ($remaining_amount ?? 0), null, false)); ?>
                        </div>
                    </div>

                    <!-- Secure Payment Badge -->
                    <div class="yatra-remaining-secure">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                        <span><?php esc_html_e('Secure SSL encrypted payment', 'yatra'); ?></span>
                    </div>
                </div>
                <?php else : ?>
                <!-- Regular Booking Summary -->
                <div class="yatra-booking-summary" data-summary-total="<?php echo esc_attr($summary_total_amount); ?>" data-summary-due="<?php echo esc_attr($summary_due_amount); ?>" data-is-remaining="no">
                    <h3><?php esc_html_e('Booking Summary', 'yatra'); ?></h3>
                    
                    <!-- Travel Details -->
                    <div class="yatra-summary-travel-details">
                        <?php 
                        $departure_time = $booking->departure_time ?? '';
                        $is_day_trip = $booking->is_day_trip ?? false;
                        $pricing_type = $booking->pricing_type ?? 'regular';
                        $price_types = $booking->price_types ?? [];
                        $traveler_counts = $booking->traveler_counts ?? [];
                        ?>
                        
                        <div class="yatra-summary-form-group">
                            <label for="travel-date"><?php esc_html_e('Travel Date', 'yatra'); ?></label>
                            <div class="yatra-summary-readonly-field">
                                <?php if ($is_day_trip && !empty($departure_time)): ?>
                                    <span class="yatra-date-display"><?php echo esc_html(\Yatra\Helpers\FormatHelper::formatDate((string) $travel_date)); ?></span>
                                    <span class="yatra-time-display"><?php echo esc_html(\Yatra\Helpers\FormatHelper::formatTimeForDisplay($departure_time)); ?></span>
                                <?php else: ?>
                                    <?php echo esc_html(\Yatra\Helpers\FormatHelper::formatDate((string) $travel_date)); ?>
                                <?php endif; ?>
                            </div>
                            <input type="hidden" id="travel-date" name="travel_date" form="yatra-booking-form" value="<?php echo esc_attr($travel_date); ?>">
                            <?php if (!empty($departure_time)): ?>
                            <input type="hidden" name="departure_time" form="yatra-booking-form" value="<?php echo esc_attr($departure_time); ?>">
                            <?php endif; ?>
                        </div>
                        
                        <?php if ($pricing_type === 'traveler_based' && !empty($price_types)): ?>
                        <!-- Traveler-based pricing: use shared traveler selector partial -->
                        <div class="yatra-summary-form-group yatra-traveler-categories">
                            <label><?php esc_html_e('Travelers', 'yatra'); ?></label>
                            <?php
                            $traveler_rows = [];
                            foreach ($price_types as $index => $pt) {
                                $pt = (object) $pt;
                                $category_id = $pt->category_id ?? $index;
                                $category_label = $pt->category_label ?? __('Traveler', 'yatra');
                                $count = isset($traveler_counts[$category_id]) ? (int) $traveler_counts[$category_id] : ($index === 0 ? 1 : 0);
                                $category_price = isset($pt->effective_price) ? (float) $pt->effective_price : ($pt->sale_price ?? $pt->discounted_price ?? $pt->original_price ?? 0);
                                $pricing_mode = (!empty($pt->pricing_mode) && $pt->pricing_mode === 'per_group') ? 'per_group' : 'per_person';
                                $age_info = '';
                                if (isset($pt->age_min) || isset($pt->age_max)) {
                                    if (isset($pt->age_min) && isset($pt->age_max)) {
                                        /* translators: 1: minimum age, 2: maximum age. */
                                        $age_info = sprintf(__('(Age %1$d-%2$d)', 'yatra'), $pt->age_min, $pt->age_max);
                                    } elseif (isset($pt->age_min)) {
                                        /* translators: %d: minimum age. */
                                        $age_info = sprintf(__('(Age %d+)', 'yatra'), $pt->age_min);
                                    } else {
                                        /* translators: %d: maximum age. */
                                        $age_info = sprintf(__('(Up to age %d)', 'yatra'), $pt->age_max);
                                    }
                                }
                                $input_id = 'traveler_' . $category_id;
                                $traveler_rows[] = [
                                    'label' => $category_label,
                                    'subtitle' => $age_info,
                                    'price_html' => $category_price > 0 ? '<span class="yatra-quantity-price">' . yatra_format_price($category_price) . '</span>' : '',
                                    'row_attrs' => [
                                        'data-category-id' => $category_id,
                                        'data-price' => $category_price,
                                        'data-pricing-mode' => $pricing_mode,
                                        'data-group-overflow' => $pt->group_overflow ?? 'block',
                                        'data-max-pax' => $pt->max_pax ?? '',
                                    ],
                                    'minus_disabled' => ($index !== 0 && $count <= 0),
                                    'plus_disabled' => false,
                                    'minus_attrs' => [
                                        'data-target' => $input_id,
                                        /* translators: %s: traveler category label (e.g. "Adult", "Child"). */
                                        'aria-label' => sprintf(__('Decrease %s', 'yatra'), $category_label),
                                    ],
                                    'plus_attrs' => [
                                        'data-target' => $input_id,
                                        /* translators: %s: traveler category label (e.g. "Adult", "Child"). */
                                        'aria-label' => sprintf(__('Increase %s', 'yatra'), $category_label),
                                    ],
                                    'input_attrs' => [
                                        'id' => $input_id,
                                        'name' => 'travelers[' . $category_id . ']',
                                        'value' => $count,
                                        'min' => 0,
                                        'max' => $trip->max_travelers ?: 20,
                                        'data-category-label' => $category_label,
                                        'data-price' => $category_price,
                                        'data-pricing-mode' => $pricing_mode,
                                        'data-group-overflow' => $pt->group_overflow ?? 'block',
                                        'data-max-pax' => $pt->max_pax ?? '',
                                    ],
                                ];
                            }
                            $traveler_display_text = !empty($traveler_rows) ? ($traveler_rows[0]['label'] . ' x ' . max(1, (int) $traveler_rows[0]['input_attrs']['value'])) : __('Traveler x 1', 'yatra');
                            $root_id = '';
                            $root_class = 'yatra-booking-field-select yatra-participants-select';
                            $container_attrs = [];
                            $display_id = 'participants-display';
                            $display_class = 'yatra-participants-display';
                            $display_attrs = [];
                            $dropdown_id = 'quantity-selector';
                            $dropdown_class = 'yatra-booking-quantity-selector';
                            $dropdown_attrs = [];
                            $icon_html = yatra_svg_icon('users', 'yatra-icon-sm');
                            $rows = $traveler_rows;
                            include YATRA_PLUGIN_PATH . 'templates/partials/traveler-selector.php';
                            ?>
                        </div>
                        <?php else: ?>
                        <!-- Regular pricing: Read-only display -->
                        <div class="yatra-summary-form-group">
                            <label for="number-of-travelers"><?php esc_html_e('Travelers', 'yatra'); ?></label>
                            <div class="yatra-summary-readonly-field">
                                <?php echo esc_html($total_travelers . ' ' . _n('traveler', 'travelers', $total_travelers, 'yatra')); ?>
                            </div>
                            <input type="hidden" id="number-of-travelers" name="number_of_travelers" form="yatra-booking-form" value="<?php echo esc_attr($total_travelers); ?>">
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Trip Info -->
                    <div class="yatra-summary-trip">
                        <?php $trip_permalink = function_exists('yatra_get_trip_permalink') ? yatra_get_trip_permalink($trip) : ''; ?>
                        <div class="yatra-summary-image">
                            <?php if (!empty($trip_permalink)) : ?>
                            <a href="<?php echo esc_url($trip_permalink ?? ''); ?>">
                            <?php endif; ?>
                                <img src="<?php echo esc_url($trip->featured_image ?? ''); ?>" alt="<?php echo esc_attr($trip->title ?? ''); ?>">
                            <?php if (!empty($trip_permalink)) : ?>
                            </a>
                            <?php endif; ?>
                        </div>
                        <div class="yatra-summary-details">
                            <?php if (!empty($trip_permalink)) : ?>
                            <h4><a href="<?php echo esc_url($trip_permalink ?? ''); ?>"><?php echo esc_html($trip->title ?? ''); ?></a></h4>
                            <?php else : ?>
                            <h4><?php echo esc_html($trip->title); ?></h4>
                            <?php endif; ?>
                            <div class="yatra-summary-meta">
                                <?php
                                $duration_days = (int) ($trip->duration_days ?? 0);
                                $duration_nights = isset($trip->duration_nights) ? (int) $trip->duration_nights : null;
                                $duration_hours = (int) ($trip->duration_hours ?? 0);
                                ?>
                                <?php if ($duration_hours > 0) : ?>
                                    <span><?php echo esc_html(yatra_format_duration(0, null, $duration_hours)); ?></span>
                                <?php elseif ($duration_days > 0) : ?>
                                    <?php if ($duration_days <= 1) : ?>
                                        <span><?php esc_html_e('Day Trip', 'yatra'); ?></span>
                                    <?php else : ?>
                                        <span><?php echo esc_html(yatra_format_duration($duration_days, $duration_nights)); ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php
                                // Resolve difficulty_level to a human label.
                                // The trip row stores difficulty_level as the
                                // classification FK id (e.g. 32), and that's
                                // what we'd otherwise render — "32" on the
                                // sidebar. Prefer the joined `difficulty_name`
                                // when present; fall back to a one-row lookup
                                // in wp_yatra_classifications when only the
                                // id arrived; finally fall back to the raw
                                // string (legacy trips that stored
                                // 'easy'/'moderate' before the FK migration).
                                $difficulty_label = '';
                                $difficulty_raw = $trip->difficulty_level ?? null;
                                if (!empty($trip->difficulty_name)) {
                                    $difficulty_label = (string) $trip->difficulty_name;
                                } elseif (is_numeric($difficulty_raw) && (int) $difficulty_raw > 0) {
                                    global $wpdb;
                                    $classifications_table = \Yatra\Database\Tables\ClassificationsTable::getTableName();
                                    $difficulty_label = (string) $wpdb->get_var($wpdb->prepare(
                                        "SELECT name FROM {$classifications_table} WHERE id = %d LIMIT 1",
                                        (int) $difficulty_raw
                                    ));
                                } elseif (is_string($difficulty_raw) && $difficulty_raw !== '') {
                                    $difficulty_label = ucfirst($difficulty_raw);
                                }
                                ?>
                                <?php if ($difficulty_label !== '') : ?>
                                <span>•</span>
                                <span><?php echo esc_html($difficulty_label); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    
                    <!-- Trip Attributes -->
                    <?php if (!empty($trip->attributes)): ?>
                        <div class="yatra-booking-attributes">
                            <h5><?php esc_html_e('Trip Features', 'yatra'); ?></h5>
                            <div class="yatra-booking-attributes-list">
                                <?php foreach ($trip->attributes as $attribute): ?>
                                    <div class="yatra-booking-attribute-item">
                                        <div class="yatra-booking-attribute-name">
                                            <?php echo esc_html($attribute['name']); ?>
                                        </div>
                                        <div class="yatra-booking-attribute-value">
                                            <?php
                                            // Display value based on field type (simplified for booking sidebar)
                                            switch ($attribute['field_type']) {
                                                case 'checkbox':
                                                    $cb_val = $attribute['value'] ?? null;
                                                    $cb_options = json_decode($attribute['field_options'] ?? '[]', true);
                                                    if (!is_array($cb_options)) {
                                                        $cb_options = [];
                                                    }
                                                    if (is_array($cb_val)) {
                                                        $labels = [];
                                                        foreach ($cb_options as $opt) {
                                                            if (!isset($opt['value'], $opt['label'])) {
                                                                continue;
                                                            }
                                                            foreach ($cb_val as $v) {
                                                                if ((string) $v === (string) $opt['value']) {
                                                                    $labels[] = $opt['label'];
                                                                    break;
                                                                }
                                                            }
                                                        }
                                                        echo esc_html($labels !== [] ? implode(', ', $labels) : '—');
                                                    } else {
                                                        echo $cb_val ? esc_html__('Yes', 'yatra') : esc_html__('No', 'yatra');
                                                    }
                                                    break;
                                                case 'select':
                                                case 'radio':
                                                    $options = json_decode($attribute['field_options'] ?? '[]', true);
                                                    if (!is_array($options)) {
                                                        $options = [];
                                                    }
                                                    $selected_value = is_array($attribute['value']) ? ($attribute['value'][0] ?? null) : ($attribute['value'] ?? null);
                                                    $matched_label = null;
                                                    foreach ($options as $option) {
                                                        if (!is_array($option) || !isset($option['value'], $option['label'])) {
                                                            continue;
                                                        }
                                                        if ((string) $option['value'] === (string) $selected_value) {
                                                            $matched_label = (string) $option['label'];
                                                            break;
                                                        }
                                                    }
                                                    if ($matched_label !== null) {
                                                        echo esc_html($matched_label);
                                                    } elseif ($selected_value !== null && $selected_value !== '') {
                                                        echo esc_html((string) $selected_value);
                                                    } else {
                                                        echo esc_html('—');
                                                    }
                                                    break;
                                                case 'date':
                                                    echo esc_html(mysql2date(get_option('date_format'), (string) $attribute['value']));
                                                    break;
                                                case 'color':
                                                    echo '<span class="yatra-booking-color-swatch" style="background-color: ' . esc_attr($attribute['value']) . ';" title="' . esc_attr($attribute['value']) . '"></span>';
                                                    break;
                                                case 'textarea':
                                                    // Truncate long text for sidebar
                                                    $text = wp_strip_all_tags($attribute['value']);
                                                    echo esc_html(substr($text, 0, 25) . (strlen($text) > 25 ? '...' : ''));
                                                    break;
                                                case 'number':
                                                    echo esc_html(number_format($attribute['value'], 0));
                                                    break;
                                                default:
                                                    // Truncate long text for sidebar
                                                    echo esc_html(substr($attribute['value'], 0, 20) . (strlen($attribute['value']) > 20 ? '...' : ''));
                                                    break;
                                            }
                                            ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Coupon Code Section
                         Server-side checks whether a coupon is already
                         applied to this booking session so the correct UI
                         (toggle-to-enter vs applied-with-remove) is rendered
                         on the FIRST byte. Without this, the page always
                         shipped with the applied-coupon block `display:none`
                         and relied on the JS `loadCouponFromSession()` GET
                         to flip the visibility — which fails on page refresh
                         in REST contexts where PHPSESSID doesn't propagate,
                         leaving the user without a remove button. -->
                    <?php
                    $applied_coupon = null;
                    if (!empty($booking) && is_object($booking)) {
                        $session_for_coupon = yatra_get_booking_session();
                        if (is_array($session_for_coupon) && !empty($session_for_coupon['coupon']['code'])) {
                            $applied_coupon = $session_for_coupon['coupon'];
                        }
                    }
                    $coupon_is_applied = !empty($applied_coupon);
                    $coupon_discount_amount_for_display = $coupon_is_applied
                        ? (float) ($applied_coupon['discount_amount'] ?? $applied_coupon['calculated_amount'] ?? 0)
                        : 0.0;
                    ?>
                    <div class="yatra-coupon-section">
                        <div class="yatra-coupon-toggle" <?php echo $coupon_is_applied ? 'style="display: none;"' : ''; ?>>
                            <button type="button" id="yatra-coupon-toggle-btn" class="yatra-coupon-toggle-btn">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M20 12v6a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-6"></path>
                                    <path d="M12 2v10"></path>
                                    <path d="m4.93 10.93 1.41 1.41"></path>
                                    <path d="m17.66 10.93-1.41 1.41"></path>
                                    <circle cx="12" cy="2" r="2"></circle>
                                </svg>
                                <?php esc_html_e('Have a coupon code?', 'yatra'); ?>
                                <svg class="yatra-coupon-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                        </div>
                        <div class="yatra-coupon-form" id="yatra-coupon-form" style="display: none;">
                            <div class="yatra-coupon-input-group">
                                <input type="text" id="yatra-coupon-code" name="coupon_code" placeholder="<?php esc_attr_e('Enter coupon code', 'yatra'); ?>" class="yatra-coupon-input" autocomplete="off">
                                <button type="button" id="yatra-apply-coupon" class="yatra-apply-coupon-btn">
                                    <?php esc_html_e('Apply', 'yatra'); ?>
                                </button>
                            </div>
                            <div id="yatra-coupon-message" class="yatra-coupon-message" style="display: none;"></div>
                        </div>
                        <!-- Applied Coupon Display — rendered visible on first paint when the
                             session already has a coupon, so the remove button is reachable
                             even before any JS runs. -->
                        <div class="yatra-applied-coupon" id="yatra-applied-coupon" <?php echo $coupon_is_applied ? '' : 'style="display: none;"'; ?>>
                            <div class="yatra-applied-coupon-info">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                                <span class="yatra-coupon-code-display"><?php echo $coupon_is_applied ? esc_html($applied_coupon['code']) : ''; ?></span>
                                <span class="yatra-coupon-discount"><?php echo $coupon_is_applied && $coupon_discount_amount_for_display > 0 ? '-' . esc_html(yatra_format_price($coupon_discount_amount_for_display)) : ''; ?></span>
                            </div>
                            <button type="button" id="yatra-remove-coupon" class="yatra-remove-coupon-btn" title="<?php esc_attr_e('Remove coupon', 'yatra'); ?>">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <line x1="18" y1="6" x2="6" y2="18"></line>
                                    <line x1="6" y1="6" x2="18" y2="18"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <!-- Additional Services Section (Premium Feature)
                         Renders as its own card BEFORE the Pricing Summary
                         (after the coupon code section). Checkbox toggles fire
                         the change handler in booking.js → updateServicesInSession()
                         → /booking/session POST → schedulePricingSummaryRefresh()
                         → /booking/summary GET → re-render the pricing-summary
                         partial below, which then shows the selected services
                         as compact line items in the price breakdown. -->
                    <?php
                    /**
                     * Filter: Get additional services for this trip
                     * Allows premium modules to add extra services to the booking
                     */
                    $additional_services = apply_filters('yatra_booking_additional_services', [], $trip_id, $total_travelers, $traveler_counts ?? [], $travel_date);

                    // Get selected services from session (set from popup)
                    $session = yatra_get_booking_session();
                    $selected_service_ids = isset($session['additional_services']) && is_array($session['additional_services'])
                        ? array_map('intval', $session['additional_services'])
                        : [];

                    if (!empty($additional_services)) :
                    ?>
                    <div class="yatra-additional-services-section">
                        <div class="yatra-services-header">
                            <h4><?php esc_html_e('Additional Services', 'yatra'); ?></h4>
                            <p class="yatra-services-subtitle"><?php esc_html_e('Enhance your trip with these optional add-ons', 'yatra'); ?></p>
                        </div>
                        <div class="yatra-services-list" id="yatra-additional-services">
                            <?php foreach ($additional_services as $service) :
                                $service_id = (int) $service['id'];
                                $service_name = $service['name'];
                                $service_description = (string) ($service['description'] ?? '');
                                $service_price = (float) $service['price'];
                                $service_price_per = $service['price_per'] ?? 'person';
                                $service_price_type = $service['price_type'] ?? 'fixed';
                                $is_required = isset($service['is_required']) && ($service['is_required'] === true || $service['is_required'] === 1 || $service['is_required'] === '1');
                                $is_included = isset($service['is_included']) && ($service['is_included'] === true || $service['is_included'] === 1 || $service['is_included'] === '1');
                                $is_selected = in_array($service_id, $selected_service_ids, false);

                                // Percentage services show "X% of trip price" (the actual
                                // dollar amount is rendered in the price-breakdown summary).
                                // Price Per does NOT apply to percentage (it's a % of the
                                // whole trip), so no per-person/day/booking suffix is added.
                                // Fixed services show the formatted amount plus the suffix.
                                if ($service_price_type === 'percentage') {
                                    $pct_display = rtrim(rtrim(number_format($service_price, 2), '0'), '.');
                                    /* translators: %s: percentage value, e.g. "17" */
                                    $price_label = sprintf(__('%s%% of trip price', 'yatra'), $pct_display);
                                } else {
                                    $price_label = yatra_format_price($service_price);
                                    if ($service_price_per === 'person') {
                                        $price_label .= ' ' . __('per person', 'yatra');
                                    } elseif ($service_price_per === 'day') {
                                        $price_label .= ' ' . __('per day', 'yatra');
                                    } else {
                                        $price_label .= ' ' . __('per booking', 'yatra');
                                    }
                                }
                                if ($is_included) {
                                    $price_label = __('Included', 'yatra');
                                }

                                $is_checked = $is_required || $is_included || $is_selected;
                                $is_disabled = $is_required || $is_included;
                            ?>
                            <?php
                            // Description shown as a hover tooltip on the
                            // whole row (no separate ⓘ icon). `title` lives
                            // on the outer .yatra-service-item so hovering
                            // anywhere in the block reveals the tooltip —
                            // the small icon variant was easy to miss.
                            $plain_description = $service_description !== '' ? wp_strip_all_tags($service_description) : '';
                            ?>
                            <div class="yatra-service-item <?php echo $is_required ? 'yatra-service-required' : ''; ?> <?php echo $is_checked ? 'yatra-service-selected' : ''; ?>"
                                 data-service-id="<?php echo esc_attr((string) $service_id); ?>"
                                 data-service-price="<?php echo esc_attr((string) $service_price); ?>"
                                 data-service-price-per="<?php echo esc_attr($service_price_per); ?>"
                                 data-is-required="<?php echo $is_required ? '1' : '0'; ?>"
                                 <?php if ($plain_description !== '') : ?>
                                 data-tooltip="<?php echo esc_attr($plain_description); ?>"
                                 aria-label="<?php echo esc_attr($plain_description); ?>"
                                 <?php endif; ?>>
                                <label class="yatra-service-label">
                                    <input type="checkbox"
                                           name="additional_services[]"
                                           value="<?php echo esc_attr((string) $service_id); ?>"
                                           <?php echo $is_checked ? 'checked' : ''; ?>
                                           <?php echo $is_disabled ? 'disabled' : ''; ?>
                                           form="yatra-booking-form">
                                    <div class="yatra-service-info">
                                        <span class="yatra-service-name"><?php echo esc_html($service_name); ?></span>
                                    </div>
                                    <span class="yatra-service-price"><?php echo esc_html($price_label); ?></span>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Price Breakdown — services + dynamic-pricing summary + totals all live
                         in one card so the sidebar reads as a single "Pricing Summary" panel. -->
                    <div class="yatra-summary-pricing" id="yatra-summary-pricing" data-pricing-type="<?php echo esc_attr($pricing_type); ?>" data-is-remaining="<?php echo esc_attr($is_remaining_payment ? 'yes' : 'no'); ?>">
                        <?php
                        // Get checkout model from booking object
                        $checkout = $booking->checkout ?? null;

                        // Surface the dynamic-pricing breakdown as a template
                        // variable so the partial can render the DP line items.
                        // CalculationService stuffs the breakdown into
                        // `pricing_calculation.dynamic_pricing` via the
                        // `yatra_price_breakdown` filter; without exposing it
                        // here the partial's DP block stays dark on first load.
                        $dynamic_pricing = $pricing_calculation['dynamic_pricing'] ?? null;
                        $currency = $pricing_calculation['currency'] ?? null;

                        // The pricing-summary partial calls $render_additional_services()
                        // at the right spot — right after the traveler/per-person rows
                        // and before the Trip Subtotal — so the services row shares the
                        // same compact "label … price" layout as the traveler row.

                        // Include pricing summary template (uses $checkout model)
                        include YATRA_PLUGIN_PATH . 'templates/partials/pricing-summary.php';
                        ?>
                    </div>

                    <?php
                    /**
                     * After the checkout's price summary (Yatra Pro's cart lists
                     * the other trips paid with this checkout here).
                     *
                     * @param array $session The booking session.
                     * @param float $linked_checkout_amount See yatra_checkout_linked_amount.
                     * @since 3.2.0
                     */
                    do_action('yatra_checkout_after_price_summary', function_exists('yatra_get_booking_session') ? (array) yatra_get_booking_session() : [], (float) $linked_checkout_amount);
                    ?>

                    <!-- Cancellation Policy -->
                    <?php
                    $refund_tiers_html = class_exists('\\Yatra\\Services\\CancellationPolicyService')
                        ? \Yatra\Services\CancellationPolicyService::listHtml((int) ($trip->id ?? 0))
                        : '';
                    if ($refund_tiers_html !== '') : ?>
                    <div class="yatra-summary-info yatra-cancellation-policy yatra-refund-policy">
                        <h4><?php esc_html_e('Refund if you cancel', 'yatra'); ?></h4>
                        <?php echo $refund_tiers_html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in listHtml(). ?>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($trip->cancellation_policy)): ?>
                    <div class="yatra-summary-info yatra-cancellation-policy">
                        <h4><?php esc_html_e('Cancellation Policy', 'yatra'); ?></h4>
                        <div class="yatra-cancellation-policy-content">
                            <?php 
                            // Process and display the cancellation policy as a paragraph
                            $policy_text = wp_strip_all_tags($trip->cancellation_policy);
                            
                            // Truncate if too long for booking summary
                            $max_length = 200;
                            if (strlen($policy_text) > $max_length) {
                                $truncated_text = substr($policy_text, 0, $max_length);
                                // Find last complete sentence within truncation
                                $last_period = strrpos($truncated_text, '.');
                                $last_exclamation = strrpos($truncated_text, '!');
                                $last_question = strrpos($truncated_text, '?');
                                
                                $last_sentence_end = max($last_period, $last_exclamation, $last_question);
                                
                                if ($last_sentence_end > $max_length * 0.7) {
                                    // If we have a complete sentence, end there
                                    $display_text = substr($truncated_text, 0, $last_sentence_end + 1);
                                } else {
                                    // Otherwise, truncate at word boundary
                                    $display_text = substr($truncated_text, 0, strrpos($truncated_text, ' ')) . '...';
                                }
                            } else {
                                $display_text = $policy_text;
                            }
                            
                            echo '<p>' . esc_html($display_text) . '</p>';
                            
                            // Show "more" indicator if truncated
                            if (strlen($policy_text) > $max_length) {
                                echo '<p class="yatra-policy-more">';
                                echo esc_html__('Full policy available on trip details page', 'yatra');
                                echo '</p>';
                            }
                            ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Booking Assurance -->
                    <div class="yatra-summary-info">
                        <h4><?php esc_html_e('Booking Assurance', 'yatra'); ?></h4>
                        <ul>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: inline-block; vertical-align: middle; margin-right: 6px;">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                                <?php esc_html_e('Instant confirmation', 'yatra'); ?>
                            </li>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: inline-block; vertical-align: middle; margin-right: 6px;">
                                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
                                </svg>
                                <?php esc_html_e('24/7 customer support', 'yatra'); ?>
                            </li>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: inline-block; vertical-align: middle; margin-right: 6px;">
                                    <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
                                    <line x1="1" y1="10" x2="23" y2="10"></line>
                                </svg>
                                <?php esc_html_e('Secure payment processing', 'yatra'); ?>
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Selected Gateway Info -->
                    <div class="yatra-gateway-info" id="yatra-gateway-info" style="display: none;">
                        <h4><?php esc_html_e('Payment Information', 'yatra'); ?></h4>
                        <div id="yatra-gateway-details"></div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

