<?php
/**
 * Single departure card for trip availability (included in a loop).
 * @package Yatra
 * @var array $card @var int $index @var object $trip_data @var string $pricing_type @var string $selected_date_filter
 */
defined('ABSPATH') || exit;
$card = $card ?? [];
$index = (int) ($index ?? 0);
$trip_data = $trip_data ?? (object) [];
$pricing_type = $pricing_type ?? 'regular';
$selected_date_filter = $selected_date_filter ?? '';
$trip_id = !empty($trip_data->id) ? (int) $trip_data->id : 0;
$max_travelers = (int) ($trip_data->max_travelers ?? 20);
$min_travelers = \Yatra\Controllers\SingleTripController::getEffectiveMinTravelers($trip_data);
$item_id = isset($card['id']) ? (string) $card['id'] : (string) $index;

// Get pricing from card (already calculated with dynamic pricing in Controller)
            $sale_price = (float) ($card['sale_price'] ?? 0);
            $original_price = (float) ($card['original_price'] ?? 0);
            
            $initial_total_price = $sale_price;

            $seats_available = (int) ($card['seats_available'] ?? 0);
            $is_limited = !empty($card['is_limited']);
            $card_status = $card['status'] ?? 'available';
            $is_sold_out = isset($card['is_sold_out']) && $card['is_sold_out'];
            if ($is_sold_out || $card_status === 'sold_out') {
                $card_status = 'sold_out';
            }

            // A sold-out departure is only bookable as a WAITLIST entry, and only
            // when the server would actually accept it — the same gate
            // BookingSessionController applies (WaitlistService::canJoinWaitlist).
            // When waitlist is unavailable the booking is rejected at the final
            // step, so the Book Now button must be blocked here rather than
            // failing late (the reported bug). Probing with 1 traveler is
            // sufficient: canJoinWaitlist requires seats_available < N, which for a
            // sold-out card (0 seats) holds for any N >= 1.
            $waitlist_available = false;
            if ($is_sold_out && class_exists('\\Yatra\\Services\\WaitlistService')) {
                $waitlist_probe = (object) [
                    'id' => (int) ($card['id'] ?? 0),
                    'seats_available' => $seats_available,
                ];
                $waitlist_available = \Yatra\Services\WaitlistService::canJoinWaitlist(
                    $trip_data,
                    $waitlist_probe,
                    1
                );
            }

// Match Y-m-d even if DB returns datetime (e.g. 2026-08-13 00:00:00)
$yatra_card_date_norm = static function ($v): string {
    $v = trim((string) $v);
    return preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : $v;
};
$sel_norm = $yatra_card_date_norm($selected_date_filter ?? '');
$card_date_norm = $yatra_card_date_norm($card['data_date'] ?? '');
$is_selected_card = ($sel_norm !== '' && $card_date_norm !== '' && $sel_norm === $card_date_norm);
$should_be_open = $is_selected_card || ($index === 0 && ($open_first_card ?? true));

// Apply Yatra date format to availability header dates when the controller returns ISO.
$yatra_format_card_date_for_display = static function ($value): string {
    $raw = trim((string) $value);
    if ($raw === '') {
        return '';
    }
    // Only transform ISO-like values; leave already-human strings unchanged.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
        return $raw;
    }
    return \Yatra\Helpers\FormatHelper::formatDate($raw);
};

$from_date_display = $yatra_format_card_date_for_display($card['from_date'] ?? '');
$to_date_display = $yatra_format_card_date_for_display($card['to_date'] ?? '');
$date_display_display = $yatra_format_card_date_for_display($card['date_display'] ?? '');

$dp_disp = $card['dynamic_pricing_display'] ?? [];
$dp_show_original = filter_var($dp_disp['show_original_price'] ?? true, FILTER_VALIDATE_BOOLEAN);
$dp_show_savings = filter_var($dp_disp['show_savings_badge'] ?? true, FILTER_VALIDATE_BOOLEAN);
$dp_show_urgency = filter_var($dp_disp['show_urgency_messages'] ?? false, FILTER_VALIDATE_BOOLEAN);
$dp_urgency_messages = [];
if (!empty($card['dynamic_pricing_urgency_messages']) && is_array($card['dynamic_pricing_urgency_messages'])) {
    $dp_urgency_messages = $card['dynamic_pricing_urgency_messages'];
}

$dp_enabled = (bool) apply_filters('yatra_dynamic_pricing_enabled', false);

// Display amounts for this card (must match traveler row data-price, including per-category DP).
$display_sale_price = $sale_price;
$display_original_price = $original_price;
$card_pricing_type_header = $card['pricing_type'] ?? $pricing_type ?? 'regular';
if ($card_pricing_type_header === 'traveler_based' && !empty($card['traveler_pricing']) && is_array($card['traveler_pricing'])) {
    $first_traveler = $card['traveler_pricing'][0];
    $first_traveler = is_array($first_traveler) ? (object) $first_traveler : $first_traveler;
    $pt_price = 0.0;
    if (isset($first_traveler->effective_price) && (float) $first_traveler->effective_price > 0) {
        $pt_price = (float) $first_traveler->effective_price;
    } elseif (isset($first_traveler->discounted_price) && (float) $first_traveler->discounted_price > 0) {
        $pt_price = (float) $first_traveler->discounted_price;
    } elseif (isset($first_traveler->original_price) && (float) $first_traveler->original_price > 0) {
        $pt_price = (float) $first_traveler->original_price;
    }
    if ($dp_enabled && $pt_price > 0) {
        $pt_orig_dp = (float) ($first_traveler->original_price ?? 0);
        $pt_disc_dp = (float) ($first_traveler->discounted_price ?? $first_traveler->sale_price ?? $first_traveler->effective_price ?? 0);
        if ($pt_disc_dp <= 0) {
            $pt_disc_dp = $pt_price;
        }
        $pt_price = (float) apply_filters('yatra_availability_price', $pt_price, $trip_id, [
            'departure_date' => $card['date'] ?? null,
            'spots_remaining' => $card['spots_remaining'] ?? null,
            'availability_id' => $item_id,
            'price_type_id' => $first_traveler->id ?? ($first_traveler->price_type_id ?? null),
            'original_price' => $pt_orig_dp > 0 ? $pt_orig_dp : $pt_price,
            'discounted_price' => $pt_disc_dp > 0 ? $pt_disc_dp : $pt_price,
        ]);
    }
    if ($pt_price > 0) {
        $display_sale_price = $pt_price;
    }
    $fo = (float) ($first_traveler->original_price ?? 0);
    if ($fo > 0) {
        $display_original_price = $fo;
    }
}
$yatra_av_badges_row_original = $dp_show_original && $display_original_price > $display_sale_price && $display_original_price > 0;
$yatra_av_badges_row_savings = $dp_show_savings && !empty($card['discount_text']);
$yatra_av_discount_is_surge = $yatra_av_badges_row_savings && strpos((string) $card['discount_text'], '+') === 0;
$initial_total_price = $display_sale_price;
?>
        <div class="yatra-availability-card <?php echo $should_be_open ? 'open' : ''; ?> <?php echo $is_selected_card ? 'selected' : ''; ?> <?php echo $is_limited ? 'limited' : ''; ?> yatra-card-status-<?php echo esc_attr($card_status); ?>"
             data-availability-id="<?php echo esc_attr($item_id); ?>"
             data-month="<?php echo esc_attr($card['data_month'] ?? ''); ?>"
             data-date="<?php echo esc_attr($card['data_date'] ?? ''); ?>"
             data-price="<?php echo esc_attr($display_sale_price); ?>"
             data-seats="<?php echo esc_attr($seats_available); ?>"
             data-min-travelers="<?php echo esc_attr($min_travelers); ?>"
             data-item="<?php echo esc_attr($item_id); ?>"
             data-index="<?php echo esc_attr($index); ?>">
            
            <!-- Card Header (Clickable) -->
            <div class="yatra-availability-card-header yatra-availability-toggle" role="button" tabindex="0" aria-label="<?php esc_attr_e('Toggle availability details', 'yatra'); ?>">
                
                <?php if (!empty($card['date_display'])): ?>
                <!-- Day Trip: Show date as header -->
                <div class="yatra-card-date-header">
                    <?php echo yatra_svg_icon('calendar', 'yatra-icon-sm'); ?>
                    <?php echo esc_html($date_display_display); ?>
                </div>
                <?php endif; ?>

                <!-- Badge row: own line below day-trip date (when present), above the main grid — avoids overlap with price/seats -->
                <div class="yatra-card-badges-container">
                    <?php if ($yatra_av_badges_row_original) : ?>
                        <span class="yatra-availability-badge-row__original" title="<?php esc_attr_e('Original price', 'yatra'); ?>"><?php echo yatra_format_price($display_original_price); ?></span>
                    <?php endif; ?>
                    <?php if ($yatra_av_badges_row_savings) : ?>
                        <span class="yatra-card-discount-badge <?php echo $yatra_av_discount_is_surge ? 'yatra-badge-higher' : 'yatra-badge-discount'; ?>"><?php echo esc_html((string) $card['discount_text']); ?></span>
                    <?php endif; ?>
                    <?php if ($dp_show_urgency && !empty($dp_urgency_messages)) : ?>
                        <?php foreach ($dp_urgency_messages as $dp_urgency_line) : ?>
                            <span class="yatra-availability-urgency-message"><?php echo esc_html((string) $dp_urgency_line); ?></span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php
                    $card_status = $card['status'] ?? 'available';
                    $is_sold_out = isset($card['is_sold_out']) && $card['is_sold_out'];

                    if ($is_sold_out || $card_status === 'sold_out') {
                        echo '<div class="yatra-badge-status yatra-badge-sold-out">' . esc_html__('Sold Out', 'yatra') . '</div>';
                    } elseif ($card_status === 'limited') {
                        echo '<div class="yatra-badge-status yatra-badge-limited">' . esc_html__('Limited', 'yatra') . '</div>';
                    } elseif ($card_status === 'blocked') {
                        echo '<div class="yatra-badge-status yatra-badge-blocked">' . esc_html__('Blocked', 'yatra') . '</div>';
                    } elseif ($card_status === 'closed') {
                        echo '<div class="yatra-badge-status yatra-badge-closed">' . esc_html__('Closed', 'yatra') . '</div>';
                    } elseif ($card_status === 'cancelled') {
                        echo '<div class="yatra-badge-status yatra-badge-cancelled">' . esc_html__('Cancelled', 'yatra') . '</div>';
                    } else {
                        echo '<div class="yatra-badge-status yatra-badge-available">' . esc_html__('Available', 'yatra') . '</div>';
                    }
                    ?>
                </div>

                <div class="yatra-card-header-grid <?php echo !empty($card['date_display']) ? 'yatra-day-trip-grid' : ''; ?>">
                    
                    <!-- Start/Departure -->
                    <div class="yatra-card-header-item">
                        <div class="yatra-card-header-label"><?php echo esc_html($card['from_label'] ?? __('Departure', 'yatra')); ?></div>
                        <div class="yatra-card-header-date"><?php echo esc_html($from_date_display); ?></div>
                        <div class="yatra-card-header-location"><?php echo esc_html($card['from_location'] ?? ''); ?></div>
                    </div>
                    
                    <!-- End/Return -->
                    <div class="yatra-card-header-item">
                        <div class="yatra-card-header-label"><?php echo esc_html($card['to_label'] ?? __('Return', 'yatra')); ?></div>
                        <div class="yatra-card-header-date"><?php echo esc_html($to_date_display); ?></div>
                        <div class="yatra-card-header-location"><?php echo esc_html($card['to_location'] ?? ''); ?></div>
                    </div>
                    
                    <!-- Seats (flexible dates: the group size limit per booking, which bookings don't reduce) -->
                    <div class="yatra-card-header-item">
                        <?php if (!empty($card['is_flexible'])): ?>
                        <div class="yatra-card-header-label"><?php esc_html_e('Group size', 'yatra'); ?></div>
                        <div class="yatra-card-header-seats"><?php
                            /* translators: %d: most travelers one booking can have. */
                            echo esc_html(sprintf(__('Up to %d', 'yatra'), $seats_available));
                        ?></div>
                        <div class="yatra-card-header-sub"><?php esc_html_e('per booking', 'yatra'); ?></div>
                        <?php else: ?>
                        <div class="yatra-card-header-label"><?php esc_html_e('Seats remaining', 'yatra'); ?></div>
                        <div class="yatra-card-header-seats <?php echo $is_limited ? 'limited' : ''; ?>"><?php echo esc_html($card['seats'] ?? '0'); ?></div>
                        <div class="yatra-card-header-sub"><?php esc_html_e('per departure', 'yatra'); ?></div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Price (sale only; struck original + % badge sit in .yatra-card-badges-container with status) -->
                    <div class="yatra-card-header-price" data-price-unit="<?php echo esc_attr($card['price_unit'] ?? 'per_person'); ?>">
                        <div class="yatra-card-price-group yatra-card-price-group--stack">
                            <?php
                            echo '<span class="yatra-sale-price">' . yatra_format_price($display_sale_price) . '</span>';
                            ?>
                        </div>
                        <span class="yatra-price-label"><?php echo esc_html($card['price_unit_label'] ?? __('per person', 'yatra')); ?></span>
                    </div>
                    
                    <!-- Toggle Arrow -->
                    <div class="yatra-card-header-arrow">
                        <svg width="20" height="20" viewBox="0 0 20 20" fill="none">
                            <path d="M5 7.5L10 12.5L15 7.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                </div>
            </div>

            <!-- Card Body (Expandable) -->
            <div class="yatra-availability-card-body">
                <div class="yatra-card-body-content">
                    <div class="yatra-card-info-grid">
                        <div class="yatra-card-info-item">
                            <div class="yatra-card-info-icon">
                                <?php echo yatra_svg_icon('calendar', 'yatra-icon-sm'); ?>
                            </div>
                            <div class="yatra-card-info-content">
                                <div class="yatra-card-info-label"><?php esc_html_e('Duration', 'yatra'); ?></div>
                                <div class="yatra-card-info-value">
                                    <?php
                                    // Prefer the per-card span (matches this card's departure/return
                                    // dates); fall back to the trip default for sample cards.
                                    $duration_days = (int) ($card['duration_days'] ?? $trip_data->duration_days ?? 1);
                                    $duration_hours = (int) ($trip_data->duration_hours ?? 0);
                                    if ($duration_hours > 0) {
                                        // Hour-based day tour: "8 Hours", not "1 Day".
                                        echo esc_html(sprintf(
                                            /* translators: %d: number of hours. */
                                            _n('%d Hour', '%d Hours', $duration_hours, 'yatra'),
                                            $duration_hours
                                        ));
                                    } else {
                                        echo esc_html($duration_days . ' ' . _n('Day', 'Days', $duration_days, 'yatra'));
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="yatra-card-info-item">
                            <div class="yatra-card-info-icon">
                                <?php echo yatra_svg_icon('users', 'yatra-icon-sm'); ?>
                            </div>
                            <div class="yatra-card-info-content">
                                <?php if (!empty($card['is_flexible'])): ?>
                                <div class="yatra-card-info-label"><?php esc_html_e('Group size', 'yatra'); ?></div>
                                <div class="yatra-card-info-value"><?php
                                    /* translators: %d: most travelers one booking can have. */
                                    echo esc_html(sprintf(_n('Up to %d traveler per booking', 'Up to %d travelers per booking', $seats_available, 'yatra'), $seats_available));
                                ?></div>
                                <?php else: ?>
                                <div class="yatra-card-info-label"><?php esc_html_e('Seats left', 'yatra'); ?></div>
                                <div class="yatra-card-info-value"><?php
                                    /* translators: %d: number of seats remaining. */
                                    echo esc_html(sprintf(_n('%d seat', '%d seats', $seats_available, 'yatra'), $seats_available));
                                ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <?php 
                        $cancellation_policy = '';
                        if (method_exists($trip_data, 'getCancellationPolicy')) {
                            $cancellation_policy = $trip_data->getCancellationPolicy();
                        } elseif (isset($trip_data->cancellation_policy)) {
                            $cancellation_policy = $trip_data->cancellation_policy;
                        }
                        
                        $cancellation_label = '';
                        $cancellation_value = '';
                        if (!empty($cancellation_policy)) {
                            // Extract cancellation info from policy
                            $policy_lower = strtolower($cancellation_policy);
                            if (strpos($policy_lower, 'free') !== false || strpos($policy_lower, 'no charge') !== false) {
                                $cancellation_label = __('Free Cancellation', 'yatra');
                                if (preg_match('/(\d+)\s*(hour|day|week)s?\s*before/i', $cancellation_policy, $matches)) {
                                    $time_value = $matches[1];
                                    $time_unit = $matches[2];
                                    $cancellation_value = sprintf(
                                        /* translators: 1: numeric amount, 2: time unit (hour/day/week), 3: plural "s" suffix if applicable. */
                                        __('Up to %1$d %2$s%3$s before', 'yatra'),
                                        $time_value,
                                        $time_unit,
                                        $time_value > 1 ? 's' : ''
                                    );
                                } else {
                                    $cancellation_value = __('No charge', 'yatra');
                                }
                            } else {
                                // Non-free cancellation
                                $cancellation_label = __('Cancellation Policy', 'yatra');
                                $cancellation_value = __('See details', 'yatra');
                            }
                        } else {
                            // No policy set: say nothing rather than a vague "May apply".
                            $cancellation_label = '';
                            $cancellation_value = '';
                        }
                        if (class_exists('\\Yatra\\Services\\CancellationPolicyService')) {
                            $refund_headline = \Yatra\Services\CancellationPolicyService::headline($trip_id);
                            if ($refund_headline !== null) {
                                $cancellation_label = __('Cancellation Policy', 'yatra');
                                $cancellation_value = $refund_headline;
                            }
                        }
                        ?>
                        <?php if ($cancellation_value !== '') : ?>
                        <div class="yatra-card-info-item">
                            <div class="yatra-card-info-icon">
                                <?php echo yatra_svg_icon('check', 'yatra-icon-sm'); ?>
                            </div>
                            <div class="yatra-card-info-content">
                                <div class="yatra-card-info-label"><?php echo esc_html($cancellation_label); ?></div>
                                <div class="yatra-card-info-value"><?php echo esc_html($cancellation_value); ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="yatra-card-traveler-section">
                        <label class="yatra-card-traveler-label"><?php esc_html_e('Travelers', 'yatra'); ?></label>
                        
                        <?php 
                        // Use card-level pricing type as source of truth
                        $card_pricing_type = $card['pricing_type'] ?? $pricing_type ?? 'regular';
                        $card_price_types = [];
                        
                        // Use availability-specific traveler_pricing for traveler-based pricing
                        if ($card_pricing_type === 'traveler_based' && !empty($card['traveler_pricing'])) {
                            $card_price_types = $card['traveler_pricing'];
                        }
                        
                        // Normalize traveler pricing to objects if array
                        $normalized_price_types = [];
                        foreach ($card_price_types as $cpt) {
                            if (is_array($cpt)) {
                                $normalized_price_types[] = (object) $cpt;
                            } else {
                                $normalized_price_types[] = $cpt;
                            }
                        }
                        ?>
                        
                        <?php if ($card_pricing_type === 'traveler_based' && !empty($normalized_price_types)): ?>
                        <!-- Traveler-based pricing: Show dynamic categories -->
                        <?php
                        // Build traveler rows directly from card-level traveler_pricing data
                        $traveler_rows = [];
                        $display_parts = [];
                        foreach ($normalized_price_types as $pt_index => $pt) {
                            $pt_label = $pt->category_label ?? $pt->label ?? __('Traveler', 'yatra');
                            $pt_pricing_mode = $pt->pricing_mode ?? 'per_person';
                            $pt_is_per_group = ($pt_pricing_mode === 'per_group');
                            $pt_category_id = $pt->category_id ?? $pt_index;
                            $pt_default = $pt_index === 0 ? $min_travelers : 0;
                            $pt_min_qty = 0;
                            $pt_max_qty = (int) min($seats_available, $max_travelers);
                            // Cap a per-group "block" category at its max group
                            // size (still bounded by seats). "per_block" mode may
                            // exceed it (additional group blocks), so skip.
                            if ($pt_is_per_group && !empty($pt->max_pax)
                                && (($pt->group_overflow ?? 'block') !== 'per_block')) {
                                $pt_max_qty = (int) min($pt_max_qty, (int) $pt->max_pax);
                            }
                            // A sold-out departure has no seats left to offer, so the
                            // first category must not still open at 1 traveler. Clamping
                            // here also disables both +/- buttons below (0 <= 0 >= 0).
                            if ($pt_default > $pt_max_qty) {
                                $pt_default = $pt_max_qty;
                            }

                            // Determine price with fallback chain
                            $pt_price = 0;
                            if (isset($pt->effective_price) && $pt->effective_price > 0) {
                                $pt_price = (float) $pt->effective_price;
                            } elseif (isset($pt->discounted_price) && $pt->discounted_price > 0) {
                                $pt_price = (float) $pt->discounted_price;
                            } elseif (isset($pt->original_price) && $pt->original_price > 0) {
                                $pt_price = (float) $pt->original_price;
                            }
                            
                            // Apply dynamic pricing to traveler category prices
                            if ($dp_enabled && $pt_price > 0) {
                                $pt_orig_dp = (float) ($pt->original_price ?? 0);
                                $pt_disc_dp = (float) ($pt->discounted_price ?? $pt->sale_price ?? $pt->effective_price ?? 0);
                                if ($pt_disc_dp <= 0) {
                                    $pt_disc_dp = $pt_price;
                                }
                                $pt_price = apply_filters('yatra_availability_price', $pt_price, $trip_id, [
                                    'departure_date' => $card['date'] ?? null,
                                    'spots_remaining' => $card['spots_remaining'] ?? null,
                                    'availability_id' => $item_id,
                                    'price_type_id' => $pt->id ?? ($pt->price_type_id ?? null),
                                    'original_price' => $pt_orig_dp > 0 ? $pt_orig_dp : $pt_price,
                                    'discounted_price' => $pt_disc_dp > 0 ? $pt_disc_dp : $pt_price,
                                ]);
                            }

                            // Age info
                            $pt_age_text = '';
                            $pt_age_min = isset($pt->age_min) ? (int) $pt->age_min : null;
                            $pt_age_max = isset($pt->age_max) ? (int) $pt->age_max : null;
                            if ($pt_age_min !== null || $pt_age_max !== null) {
                                if ($pt_age_min !== null && $pt_age_max !== null) {
                                    /* translators: 1: minimum age, 2: maximum age. */
                                    $pt_age_text = sprintf(__('(Age %1$d-%2$d)', 'yatra'), $pt_age_min, $pt_age_max);
                                } elseif ($pt_age_min !== null) {
                                    /* translators: %d: minimum age. */
                                    $pt_age_text = sprintf(__('(Age %d+)', 'yatra'), $pt_age_min);
                                } else {
                                    /* translators: %d: maximum age. */
                                    $pt_age_text = sprintf(__('(Up to age %d)', 'yatra'), $pt_age_max);
                                }
                            }
                            
                            // Build pricing label for per_group mode
                            $pricing_label = '';
                            if ($pt_is_per_group) {
                                if (!empty($pt->min_pax) && !empty($pt->max_pax)) {
                                    /* translators: 1: minimum pax for the group price, 2: maximum pax. */
                                    $pricing_label = sprintf(__('per group (%1$d-%2$d pax)', 'yatra'), $pt->min_pax, $pt->max_pax);
                                } elseif (!empty($pt->max_pax)) {
                                    /* translators: %d: maximum pax for the group price. */
                                    $pricing_label = sprintf(__('per group (up to %d pax)', 'yatra'), $pt->max_pax);
                                } elseif (!empty($pt->min_pax)) {
                                    /* translators: %d: minimum pax for the group price. */
                                    $pricing_label = sprintf(__('per group (%d+ pax)', 'yatra'), $pt->min_pax);
                                } else {
                                    $pricing_label = __('per group', 'yatra');
                                }
                            }
                            
                            // Build price HTML
                            $pt_price_html = '';
                            if ($pt_price > 0) {
                                $pt_price_html = '<div class="yatra-quantity-price-wrapper">';
                                $pt_price_html .= '<span class="yatra-quantity-price">' . yatra_format_price($pt_price) . '</span>';
                                if ($pt_is_per_group) {
                                    $pt_price_html .= '<span class="yatra-pricing-mode-label yatra-pricing-mode-group">' . esc_html($pricing_label) . '</span>';
                                }
                                $pt_price_html .= '</div>';
                            }

                            $input_id = 'traveler_' . $pt_category_id;

                            $traveler_rows[] = [
                                'label' => $pt_label,
                                'subtitle' => $pt_age_text,
                                'price_html' => $pt_price_html,
                                'row_attrs' => [
                                    'data-category-id' => $pt_category_id,
                                    'data-price' => $pt_price,
                                    'data-pricing-mode' => $pt_pricing_mode,
                                    'data-group-overflow' => $pt->group_overflow ?? 'block',
                                    'data-max-pax' => $pt->max_pax ?? '',
                                ],
                                'minus_disabled' => $pt_default <= $pt_min_qty,
                                'plus_disabled' => $pt_default >= $pt_max_qty,
                                'minus_attrs' => [
                                    'data-target' => $input_id,
                                    'data-item' => $item_id,
                                    'data-category' => $pt_category_id,
                                    /* translators: %s: traveler category label (e.g. "Adult", "Child"). */
                                    'aria-label' => sprintf(__('Decrease %s', 'yatra'), $pt_label),
                                ],
                                'plus_attrs' => [
                                    'data-target' => $input_id,
                                    'data-item' => $item_id,
                                    'data-category' => $pt_category_id,
                                    /* translators: %s: traveler category label (e.g. "Adult", "Child"). */
                                    'aria-label' => sprintf(__('Increase %s', 'yatra'), $pt_label),
                                ],
                                'input_attrs' => [
                                    'id' => $input_id,
                                    'name' => 'travelers[' . $pt_category_id . ']',
                                    'value' => $pt_default,
                                    'min' => $pt_min_qty,
                                    'max' => $pt_max_qty,
                                    'data-item' => $item_id,
                                    'data-category' => $pt_category_id,
                                    'data-category-label' => $pt_label,
                                    'data-price' => $pt_price,
                                    'data-pricing-mode' => $pt_pricing_mode,
                                    'data-group-overflow' => $pt->group_overflow ?? 'block',
                                    'data-max-pax' => $pt->max_pax ?? '',
                                ],
                            ];

                            if ($pt_default > 0) {
                                $display_parts[] = $pt_label . ' x ' . $pt_default;
                            }
                        }
                        
                        $traveler_display_text = !empty($display_parts) ? implode(', ', $display_parts) : __('Select travelers', 'yatra');
                        
                        // Setup variables for traveler-selector.php using availability-specific data
                        $root_id = '';
                        $root_class = 'yatra-booking-field-select yatra-participants-select yatra-availability-participants';
                        $container_attrs = [
                            'data-item' => $item_id,
                        ];

                        $display_id = 'participants-display';
                        $display_class = 'yatra-participants-display yatra-availability-participants-display';
                        $display_attrs = [
                            'data-item' => $item_id,
                        ];

                        $dropdown_id = '';
                        $dropdown_class = 'yatra-booking-quantity-selector yatra-availability-quantity-selector';
                        $dropdown_attrs = [
                            'data-item' => $item_id,
                        ];

                        $display_text = $traveler_display_text;
                        $icon_html = yatra_svg_icon('users', 'yatra-icon-sm');
                        $rows = $traveler_rows;

                        include YATRA_PLUGIN_PATH . 'templates/partials/traveler-selector.php';
                        ?>
                        <?php else: ?>
                        <!-- Regular pricing: Show simple number of travelers -->
                        <?php
                        // A sold-out departure offers no seats, so the counter must start
                        // at 0 (not 1) and both controls stay disabled. Only the ceiling
                        // was capacity-aware before, which left sold-out cards showing a
                        // selectable traveler.
                        $simple_max_qty = (int) min($seats_available, $max_travelers);
                        $simple_qty = $simple_max_qty > 0 ? min($min_travelers, $simple_max_qty) : 0;
                        $simple_min_qty = $simple_qty;
                        ?>
                        <div class="yatra-booking-travelers-simple yatra-availability-travelers-simple" data-item="<?php echo esc_attr($item_id); ?>">
                            <div class="yatra-booking-field-icon">
                                <?php echo yatra_svg_icon('users', 'yatra-icon-sm'); ?>
                            </div>
                            <div class="yatra-quantity-controls-inline">
                                <button type="button" class="yatra-quantity-btn yatra-quantity-minus" data-target="num-travelers-<?php echo esc_attr($item_id); ?>" aria-label="<?php esc_attr_e('Decrease travelers', 'yatra'); ?>" disabled>
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4"/>
                                    </svg>
                                </button>
                                <input type="number"
                                       id="num-travelers-<?php echo esc_attr($item_id); ?>"
                                       class="yatra-quantity-input-simple yatra-availability-num-travelers"
                                       data-item="<?php echo esc_attr($item_id); ?>"
                                       value="<?php echo esc_attr($simple_qty); ?>"
                                       min="<?php echo esc_attr($simple_min_qty); ?>"
                                       max="<?php echo esc_attr($simple_max_qty); ?>"
                                       readonly
                                       data-price="<?php echo esc_attr($display_sale_price); ?>">
                                <button type="button" class="yatra-quantity-btn yatra-quantity-plus" data-target="num-travelers-<?php echo esc_attr($item_id); ?>" aria-label="<?php esc_attr_e('Increase travelers', 'yatra'); ?>"<?php echo $simple_qty >= $simple_max_qty ? ' disabled' : ''; ?>>
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                                    </svg>
                                </button>
                            </div>
                            <span class="yatra-travelers-label"><?php esc_html_e('travelers', 'yatra'); ?></span>
                        </div>
                        <?php endif; ?>

                        <div class="yatra-card-action-help"><?php esc_html_e('Select travelers to update the total, then click Book Now.', 'yatra'); ?></div>
                    </div>
                </div>
                
                <!-- Booking Row at Bottom -->
                <div class="yatra-card-booking-row">
                    <div class="yatra-card-total-box">
                        <div class="yatra-card-total-label"><?php esc_html_e('Total', 'yatra'); ?></div>
                        <div class="yatra-card-total-note" data-item="<?php echo esc_attr($item_id); ?>"><?php esc_html_e('for 1 traveler', 'yatra'); ?></div>
                        <div class="yatra-card-total-amount" data-item="<?php echo esc_attr($item_id); ?>" data-base-price="<?php echo esc_attr($initial_total_price); ?>">
                            <?php 
                            $formatted_total = yatra_format_price($initial_total_price);
                            echo esc_html($formatted_total);
                            ?>
                        </div>
                    </div>
                    <?php 
                    // Prepare price_types JSON for JavaScript
                    $price_types_json = '';
                    if (!empty($normalized_price_types)) {
                        $price_types_for_js = array_map(function($pt) {
                            $pt = (object) $pt;
                            return [
                                'category_id' => $pt->category_id ?? null,
                                'category_label' => $pt->category_label ?? $pt->label ?? '',
                                'original_price' => $pt->original_price ?? 0,
                                'sale_price' => $pt->sale_price ?? null,
                                'discounted_price' => $pt->discounted_price ?? null,
                                'effective_price' => $pt->effective_price ?? $pt->sale_price ?? $pt->discounted_price ?? $pt->original_price ?? 0,
                                'age_min' => $pt->age_min ?? null,
                                'age_max' => $pt->age_max ?? null,
                            ];
                        }, $normalized_price_types);
                        $price_types_json = wp_json_encode($price_types_for_js);
                    }
                    
                    // Get departure time - prefer card data, fallback to from_date if it looks like time
                    $card_departure_time = '';
                    if (!empty($card['departure_time'])) {
                        $card_departure_time = $card['departure_time'];
                    } elseif (!empty($card['from_date']) && preg_match('/^\d{1,2}:\d{2}\s*(AM|PM)?$/i', $card['from_date'])) {
                        $card_departure_time = $card['from_date'];
                    }
                    
                    // Is this a day trip?
                    $is_card_day_trip = !empty($card['is_day_trip']) || !empty($card['date_display']);
                    ?>
                    <?php if ($is_sold_out && !$waitlist_available): ?>
                    <?php // Sold out and no waitlist available: block booking here.
                          // The server would reject this at the final step
                          // (BookingSessionController → code 'sold_out'), so we
                          // disable the button instead of letting the customer go
                          // all the way through and fail. ?>
                    <button type="button"
                       class="yatra-card-book-btn yatra-card-book-btn--sold-out"
                       disabled
                       aria-disabled="true"
                       data-item="<?php echo esc_attr($item_id); ?>">
                        <span class="yatra-card-book-btn-text">
                            <span class="yatra-card-book-btn-title"><?php esc_html_e('Sold Out', 'yatra'); ?></span>
                            <span class="yatra-card-book-btn-subtitle"><?php esc_html_e('No seats available', 'yatra'); ?></span>
                        </span>
                    </button>
                    <?php else: ?>
                    <button type="button"
                       class="yatra-card-book-btn<?php echo ($is_sold_out && $waitlist_available) ? ' yatra-card-book-btn--waitlist' : ''; ?>"
                       data-trip-id="<?php echo esc_attr($trip_id); ?>"
                       data-availability-id="<?php echo esc_attr($item_id); ?>"
                       data-date="<?php echo esc_attr($card['data_date'] ?? ''); ?>"
                       data-departure-time="<?php echo esc_attr($card_departure_time); ?>"
                       data-is-day-trip="<?php echo $is_card_day_trip ? '1' : '0'; ?>"
                       data-pricing-type="<?php echo esc_attr($card_pricing_type); ?>"
                       data-price-types="<?php echo esc_attr($price_types_json); ?>"
                       data-price="<?php echo esc_attr($display_sale_price); ?>"
                       data-item="<?php echo esc_attr($item_id); ?>">
                        <?php echo yatra_svg_icon('shopping-cart', 'yatra-icon-sm'); ?>
                        <span class="yatra-card-book-btn-text">
                            <?php if ($is_sold_out && $waitlist_available): ?>
                            <span class="yatra-card-book-btn-title"><?php esc_html_e('Join Waitlist', 'yatra'); ?></span>
                            <span class="yatra-card-book-btn-subtitle"><?php esc_html_e('Sold out — join the waitlist', 'yatra'); ?></span>
                            <?php else: ?>
                            <span class="yatra-card-book-btn-title"><?php esc_html_e('Book Now', 'yatra'); ?></span>
                            <span class="yatra-card-book-btn-subtitle"><?php esc_html_e('Continue to booking', 'yatra'); ?></span>
                            <?php endif; ?>
                        </span>
                    </button>
                    <?php
                    /**
                     * After a departure's Book Now button (e.g. Yatra Pro's "Add to cart").
                     *
                     * @param int   $trip_id
                     * @param array $card       The departure card's data.
                     * @param bool  $waitlist   Book Now joins the waitlist (sold out).
                     * @since 3.2.0
                     */
                    do_action('yatra_availability_card_after_book_button', (int) $trip_id, is_array($card) ? $card : [], (bool) ($is_sold_out && $waitlist_available));
                    ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
