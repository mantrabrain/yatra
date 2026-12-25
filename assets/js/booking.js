/**
 * Booking Page JavaScript
 *
 * Uses FormData API to automatically collect all form fields
 * and submit via REST API
 *
 * @package Yatra
 */

// Translation helper. Resolves through `wp.i18n.__` when WordPress's i18n
// runtime is enqueued (it is — `yatra-booking` declares `wp-i18n` as a
// dependency in FrontendAssetsProvider). Falls back to the source string if
// wp.i18n is unavailable so the page never breaks on older environments.
(function () {
    var i18n = (window.wp && window.wp.i18n) ? window.wp.i18n : null;
    if (i18n && typeof i18n.__ === 'function') {
        window.__ = function (text, domain) { return i18n.__(text, domain || 'yatra'); };
        window._n = function (s, p, n, domain) { return i18n._n(s, p, n, domain || 'yatra'); };
        window._x = function (text, ctx, domain) { return i18n._x(text, ctx, domain || 'yatra'); };
        // Always bind WordPress's own sprintf (it substitutes %d/%s/%1$s).
        // Do NOT defer to a pre-existing window.sprintf: a theme or other
        // plugin can define an incompatible global that leaves placeholders
        // unsubstituted (the cause of literal "%d"/"%s" in the UI).
        if (typeof i18n.sprintf === 'function') {
            window.sprintf = function () { return i18n.sprintf.apply(i18n, arguments); };
        } else if (typeof window.sprintf !== 'function') {
            window.sprintf = function (fmt) { return fmt; };
        }
    } else {
        // wp.i18n not present — install passthroughs only if nothing usable
        // exists yet (don't clobber a real binding installed earlier).
        if (typeof window.__ !== 'function') window.__ = function (text) { return text; };
        if (typeof window._n !== 'function') window._n = function (s, p, n) { return n === 1 ? s : p; };
        if (typeof window._x !== 'function') window._x = function (text) { return text; };
        if (typeof window.sprintf !== 'function') window.sprintf = function (fmt) { return fmt; };
    }
})();

// Parse a numeric min/max attribute while preserving a legitimate 0.
// `parseInt(el.getAttribute('max')) || 20` treated max="0" — what a sold-out
// departure renders — as "unset" and fell back to the placeholder ceiling, so
// the guest selector stayed usable and ignored the departure's real capacity.
// Only an absent or non-numeric value may fall back. Installed once and shared
// by every frontend script, so load order does not matter.
if (typeof window.yatraNumOr !== 'function') {
    window.yatraNumOr = function (raw, fallback) {
        var parsed = parseInt(raw, 10);
        return isNaN(parsed) ? fallback : parsed;
    };
}

(function($) {
    'use strict';

    // API configuration - available throughout the module
    const apiUrl = window.yatraBookingData?.apiUrl || '/wp-json/yatra/v1';
    const nonce = window.yatraBookingData?.nonce || '';

    // Unified REST base resolver with plain-permalink support
    const getRestBase = () => {
        const siteUrl = window.yatraBookingData?.siteUrl || window.location.origin || '';
        let base =
            window.yatraBookingData?.apiUrl ||
            window.yatraBookingData?.restUrl ||
            (window.wpApiSettings && window.wpApiSettings.root) ||
            `${siteUrl.replace(/\/$/, '')}/wp-json`;
        base = base.replace(/\/$/, '');
        const permalinkStructure =
            window.yatraBookingData?.permalinkStructure ||
            window.yatraTripData?.permalinkStructure ||
            window.yatraAdmin?.permalinkStructure ||
            '';
        // Default to plain when structure is unknown to avoid 404s under Plain permalinks
        const isPlain = permalinkStructure === 'plain' || !permalinkStructure;
        return { base, isPlain };
    };

    $(document).ready(function() {
        const $form = $('#yatra-booking-form');
        const $submitBtn = $('#yatra-submit-booking');

        // --- Error summary (3.3.5) ---
        // The browser's own check stops the submit at the first empty required
        // field and shows one tooltip at a time, so on a phone the customer
        // fixed a field, tapped "Complete booking", scrolled to the next one,
        // and so on. The browser still decides what is invalid (nothing is
        // bypassed); we only replace its tooltip with one list of every problem
        // at the top of the form, each linked to its field.
        (function initErrorSummary() {
            const form = $form[0];
            if (!form || !form.addEventListener) {
                return;
            }
            let invalid = [];
            let timer = null;
            const labelFor = function (el) {
                const $el = $(el);
                // A checkbox wrapped in its <label> ("I have read and agree to…").
                let label = $el.closest('label').text()
                    || $el.closest('.yatra-form-group, .yatra-checkbox-group, .yatra-terms-group').find('label').first().text();
                if (!label) {
                    label = $el.attr('aria-label') || $el.attr('placeholder') || $el.attr('name') || '';
                }
                label = String(label).replace(/\*/g, '').replace(/\s+/g, ' ').trim();
                // "First Name" appears for the contact and for each traveller:
                // name the traveller ("Traveler 2: First Name").
                const group = $el.closest('.yatra-traveler-form').find('.yatra-traveler-title').first().text().trim();
                if (group && label) {
                    label = group + ' – ' + label;
                }
                return label;
            };
            const focusTarget = function (el) {
                // Custom selects keep the native <select> hidden: send focus to
                // the visible control next to it.
                if ($(el).is(':visible')) {
                    return el;
                }
                const $proxy = $(el).closest('.yatra-form-group').find('input:visible, button:visible, [tabindex]:visible').first();
                return $proxy.length ? $proxy[0] : el;
            };
            const render = function () {
                timer = null;
                const items = invalid;
                invalid = [];
                if (!items.length) {
                    return;
                }
                let $summary = $('#yatra-booking-error-summary');
                if (!$summary.length) {
                    $summary = $('<div id="yatra-booking-error-summary" class="yatra-error-summary" role="alert" tabindex="-1"></div>');
                    $form.prepend($summary);
                }
                const $list = $('<ul></ul>');
                const seen = {};
                items.forEach(function (el, i) {
                    const label = labelFor(el);
                    const missing = el.validity && el.validity.valueMissing;
                    const msg = el.validationMessage || __('This field is required', 'yatra');
                    const key = (el.name || '') + '|' + label;
                    if (seen[key]) {
                        return;
                    }
                    seen[key] = true;
                    // An empty field is listed by name; anything else (an email
                    // without "@", a short password) also says what is wrong.
                    const text = label ? (missing ? label : label + ': ' + msg) : msg;
                    const $a = $('<a href="#"></a>').text(text);
                    $a.on('click', function (e) {
                        e.preventDefault();
                        const t = focusTarget(el);
                        if (t && t.scrollIntoView) { t.scrollIntoView({ block: 'center' }); }
                        if (t && t.focus) { t.focus(); }
                    });
                    $list.append($('<li></li>').append($a));
                });
                const count = $list.children().length;
                $summary.empty()
                    .append($('<p class="yatra-error-summary-title"></p>').text(sprintf(
                        /* translators: %d: number of fields to fix. */
                        _n('Please complete %d field before booking:', 'Please complete %d fields before booking:', count, 'yatra'),
                        count
                    )))
                    .append($list)
                    .show();
                if ($summary[0].scrollIntoView) { $summary[0].scrollIntoView({ block: 'start' }); }
                $summary[0].focus({ preventScroll: true });
            };
            form.addEventListener('invalid', function (e) {
                e.preventDefault(); // no one-at-a-time browser tooltip
                const el = e.target;
                $(el).addClass('error').attr('aria-invalid', 'true');
                invalid.push(el);
                if (!timer) { timer = setTimeout(render, 0); }
            }, true);
            $form.on('input change', '.error', function () {
                if (this.checkValidity && this.checkValidity()) {
                    $(this).removeClass('error').removeAttr('aria-invalid');
                }
            });
            $form.on('submit', function () {
                $('#yatra-booking-error-summary').hide();
            });
        })();

        // --- Guest "Create an account" reveal ---
        // The optional account-creation block (#yatra-account-fields) ships hidden
        // with non-required password inputs. Without this handler the guest can
        // tick "Create an account" but never see a password field, so either no
        // account is created (empty password) or autofill populates the hidden
        // field asymmetrically and the server rejects with "Passwords do not
        // match" — with no visible field to correct. Reveal + require the fields
        // only when opted in; hide + clear + un-require otherwise so a pure-guest
        // submit is never blocked and no stale/autofilled password is sent.
        (function initCreateAccountToggle() {
            const $accountFields = $('#yatra-account-fields');
            const $checkbox = $('#create-account');
            if (!$accountFields.length || !$checkbox.length) {
                return;
            }
            const $pw = $accountFields.find('#account_password');
            const $pwConfirm = $accountFields.find('#account_password_confirm');

            const applyState = function (checked) {
                if (checked) {
                    $accountFields.show();
                    $pw.add($pwConfirm).attr('required', 'required');
                } else {
                    $accountFields.hide();
                    $pw.add($pwConfirm).removeAttr('required').val('');
                }
            };

            // Honor the current state on load (covers browser-restored checkboxes).
            applyState($checkbox.is(':checked'));
            $checkbox.on('change', function () {
                applyState($(this).is(':checked'));
            });
        })();
        // --- "I am travelling too" (Settings → Booking) ---
        // Ticked: Traveler 1 gets the booker's details for every field both
        // sections ask for (same field id: first_name, last_name, email, …) and
        // keeps following them. A field the customer then changes by hand is
        // left alone. Unticked: the copied values are cleared again, so someone
        // booking for another person types that person's details. Delegated,
        // because the traveller forms are re-rendered over AJAX.
        (function initBookerIsTraveler() {
            const copied = {};
            const isOn = function () {
                return $('#yatra-booker-is-traveler').is(':checked');
            };
            const travelerField = function (key) {
                return $('[name="travelers[1][' + key + ']"]').first();
            };
            const copyable = function ($el) {
                const type = String($el.attr('type') || '').toLowerCase();
                return $el.length && ['checkbox', 'radio', 'file', 'hidden', 'password'].indexOf(type) === -1;
            };
            const contactKeys = function () {
                const keys = [];
                $('[name^="contact_"]').each(function () {
                    const key = String(this.name || '').slice('contact_'.length);
                    if (key && !/[\[\]]/.test(key) && copyable($(this)) && keys.indexOf(key) === -1) {
                        keys.push(key);
                    }
                });
                return keys;
            };
            const setValue = function ($el, value) {
                const el = $el.get(0);
                if (el && el._flatpickr) {
                    el._flatpickr.setDate(value || null, false);
                } else {
                    $el.val(value);
                }
                $el.trigger('input').trigger('change');
            };
            const copyKey = function (key, force) {
                const $t = travelerField(key);
                if (!copyable($t)) {
                    return;
                }
                const value = String($('[name="contact_' + key + '"]').first().val() || '');
                // A select only takes a value it offers.
                if ($t.is('select') && value !== '' && !$t.find('option').filter(function () { return this.value === value; }).length) {
                    return;
                }
                const current = String($t.val() || '');
                if (!force && copied[key] !== undefined && current !== copied[key]) {
                    return; // changed by the customer: theirs now
                }
                if (current !== value) {
                    setValue($t, value);
                }
                copied[key] = value;
            };
            const applyAll = function () {
                contactKeys().forEach(function (key) { copyKey(key, true); });
            };
            const clearCopied = function () {
                Object.keys(copied).forEach(function (key) {
                    const $t = travelerField(key);
                    if ($t.length && String($t.val() || '') === copied[key]) {
                        setValue($t, '');
                    }
                    delete copied[key];
                });
            };
            $(document).on('change', '#yatra-booker-is-traveler', function () {
                if ($(this).is(':checked')) {
                    applyAll();
                } else {
                    clearCopied();
                }
            });
            $(document).on('input change', '[name^="contact_"]', function () {
                if (!isOn()) {
                    return;
                }
                const key = String(this.name || '').slice('contact_'.length);
                if (key && !/[\[\]]/.test(key)) {
                    copyKey(key, false);
                }
            });
            if (isOn()) {
                applyAll(); // a browser-restored tick
            }
        })();

        const isRemainingPayment = Boolean(window.yatraBookingData?.isRemainingPayment) || ($form.data('is-remaining-payment') === 'yes');
        const remainingAmount = isRemainingPayment
            ? parseFloat(window.yatraBookingData?.remainingAmount ?? $form.data('payment-due')) || 0
            : 0;
        const totalRemainingAmount = isRemainingPayment
            ? parseFloat(window.yatraBookingData?.totalAmount ?? (remainingAmount + (window.yatraBookingData?.amountPaid || 0))) || remainingAmount
            : null;
        
        // Get pricing data
        const pricePerPerson = parseFloat($('input[name="trip_price"]').val()) || window.yatraBookingData?.tripPrice || 0;
        // Use global currency from settings (prioritize yatraBookingData which uses global currency)
        const currency = window.yatraBookingData?.currency || $('input[name="currency"]').val() || 'USD';
        const depositPercentage = window.yatraBookingData?.depositPercentage || 20;
        const partialPercentage = window.yatraBookingData?.partialPercentage || 30;

        window.yatraBookingSummary = window.yatraBookingSummary || {};
        
        // Coupon state
        let appliedCoupon = null;
        
        // Group discount state (used for dynamic updates when traveler count changes)
        let appliedGroupDiscount = null;
        const groupDiscounts = window.yatraBookingData?.groupDiscounts || [];

        // Country options for dynamically added travelers
        const countryOptions = generateCountryOptions();

        /**
         * Generate country select options HTML.
         *
         * Each English country name is wrapped in `__()` so it's
         * extractable and translatable per WordPress conventions.
         * Keys (ISO 3166-1 alpha-2 codes) are untranslated, as they
         * should be — they're identifiers, not user-facing text.
         */
        function generateCountryOptions() {
            const countries = {
                'AF': __('Afghanistan', 'yatra'), 'AL': __('Albania', 'yatra'), 'DZ': __('Algeria', 'yatra'), 'AR': __('Argentina', 'yatra'),
                'AU': __('Australia', 'yatra'), 'AT': __('Austria', 'yatra'), 'BD': __('Bangladesh', 'yatra'), 'BE': __('Belgium', 'yatra'),
                'BR': __('Brazil', 'yatra'), 'BT': __('Bhutan', 'yatra'), 'CA': __('Canada', 'yatra'), 'CN': __('China', 'yatra'),
                'CO': __('Colombia', 'yatra'), 'CZ': __('Czech Republic', 'yatra'), 'DK': __('Denmark', 'yatra'), 'EG': __('Egypt', 'yatra'),
                'FI': __('Finland', 'yatra'), 'FR': __('France', 'yatra'), 'DE': __('Germany', 'yatra'), 'GR': __('Greece', 'yatra'),
                'HK': __('Hong Kong', 'yatra'), 'HU': __('Hungary', 'yatra'), 'IS': __('Iceland', 'yatra'), 'IN': __('India', 'yatra'),
                'ID': __('Indonesia', 'yatra'), 'IE': __('Ireland', 'yatra'), 'IL': __('Israel', 'yatra'), 'IT': __('Italy', 'yatra'),
                'JP': __('Japan', 'yatra'), 'KE': __('Kenya', 'yatra'), 'KR': __('South Korea', 'yatra'), 'MY': __('Malaysia', 'yatra'),
                'MV': __('Maldives', 'yatra'), 'MX': __('Mexico', 'yatra'), 'NL': __('Netherlands', 'yatra'), 'NZ': __('New Zealand', 'yatra'),
                'NP': __('Nepal', 'yatra'), 'NO': __('Norway', 'yatra'), 'PK': __('Pakistan', 'yatra'), 'PE': __('Peru', 'yatra'),
                'PH': __('Philippines', 'yatra'), 'PL': __('Poland', 'yatra'), 'PT': __('Portugal', 'yatra'), 'RO': __('Romania', 'yatra'),
                'RU': __('Russia', 'yatra'), 'SA': __('Saudi Arabia', 'yatra'), 'SG': __('Singapore', 'yatra'), 'ZA': __('South Africa', 'yatra'),
                'ES': __('Spain', 'yatra'), 'LK': __('Sri Lanka', 'yatra'), 'SE': __('Sweden', 'yatra'), 'CH': __('Switzerland', 'yatra'),
                'TW': __('Taiwan', 'yatra'), 'TH': __('Thailand', 'yatra'), 'TR': __('Turkey', 'yatra'), 'AE': __('United Arab Emirates', 'yatra'),
                'GB': __('United Kingdom', 'yatra'), 'US': __('United States', 'yatra'), 'VN': __('Vietnam', 'yatra')
            };

            let options = '<option value="">' + __('Select Country', 'yatra') + '</option>';
            for (const [code, name] of Object.entries(countries)) {
                options += `<option value="${code}">${name}</option>`;
            }
            return options;
        }

        /**
         * Get current traveler count
         */
        function getTravelerCount() {
            // Check if we have category-based pricing (dropdown style)
            const categoryInputs = $('.yatra-qty-input[data-category-id]');
            if (categoryInputs.length > 0) {
                let total = 0;
                categoryInputs.each(function() {
                    total += parseInt($(this).val()) || 0;
                });
                return total || 1;
            }
            
            // Fallback to simple number input or traveler forms
            const simpleInput = $('#number-of-travelers').val();
            if (simpleInput) {
                return parseInt(simpleInput) || 1;
            }
            
            return $('.yatra-traveler-form').length || 1;
        }
        
        /**
         * Check if using traveler-based pricing
         */
        function isTravelerBasedPricing() {
            return $('.yatra-summary-pricing').data('pricing-type') === 'traveler_based';
        }
        
        /**
         * Calculate total for traveler-based pricing
         */
        function calculateTravelerBasedTotal() {
            let total = 0;
            $('.yatra-qty-input[data-category-id]').each(function() {
                const count = parseInt($(this).val()) || 0;
                const price = parseFloat($(this).data('price')) || 0;
                const $row = $(this).closest('.yatra-quantity-row');
                const pricingMode = $(this).data('pricing-mode') || $row.data('pricing-mode') || 'per_person';
                const groupOverflow = $(this).data('group-overflow') || $row.data('group-overflow') || 'block';
                const maxPax = parseInt($(this).data('max-pax') || $row.data('max-pax')) || 0;

                if (pricingMode === 'per_group') {
                    // Per group: one flat price for the whole group, or one flat
                    // price per block of maxPax people when overflow is "per_block".
                    if (count > 0) {
                        total += (groupOverflow === 'per_block' && maxPax > 0)
                            ? price * Math.ceil(count / maxPax)
                            : price;
                    }
                } else {
                    // Per person: charge per traveler
                    total += count * price;
                }
            });
            return total;
        }
        
        /**
         * Debounce timer for AJAX calls
         */
        let summaryDebounceTimer = null;

        /**
         * Update the dropdown display text for traveler-based pricing
         */
        function updateTravelersDisplayText() {
            const parts = [];
            $('.yatra-qty-input[data-category-id]').each(function() {
                const count = parseInt($(this).val()) || 0;
                const categoryLabel = $(this).closest('.yatra-quantity-row').find('.yatra-quantity-title').text();
                if (count > 0) {
                    parts.push(sprintf(
                        /* translators: 1: traveler category label, 2: count. */
                        __('%1$s x %2$d', 'yatra'),
                        categoryLabel,
                        count
                    ));
                }
            });
            const displayText = parts.length > 0 ? parts.join(', ') : __('Select travelers', 'yatra');
            $('#yatra-travelers-display').text(displayText);
        }
        
        /**
         * Update display text for regular pricing
         */
        function updateRegularTravelersDisplayText(count) {
            $('#yatra-travelers-display-regular').text(sprintf(
                /* translators: %d: number of travelers on this booking. */
                _n('%d traveler', '%d travelers', count, 'yatra'),
                count
            ));
        }

        
        /**
         * Format currency
         */
        function formatCurrency(amount, currencyCode) {
            // Get currency formatting settings from global settings
            const currencyPosition = window.yatraBookingData?.currencyPosition || 'before';
            let decimalPlaces = parseInt(String(window.yatraBookingData?.decimalPlaces ?? '2'), 10);
            if (Number.isNaN(decimalPlaces)) {
                decimalPlaces = 2;
            }
            decimalPlaces = Math.max(0, Math.min(4, decimalPlaces));
            const thousandSeparator = window.yatraBookingData?.thousandSeparator || ',';
            const decimalSeparator = window.yatraBookingData?.decimalSeparator || '.';
            
            // Currency symbols matching PHP yatra_get_currency_symbol function
            const symbols = {
                'USD': '$', 'EUR': '€', 'GBP': '£', 'JPY': '¥', 'CNY': '¥',
                'INR': '₹', 'NPR': 'Rs', 'AUD': 'A$', 'CAD': 'C$', 'CHF': 'CHF',
                'NZD': 'NZ$', 'SGD': 'S$', 'HKD': 'HK$', 'KRW': '₩', 'THB': '฿',
                'MYR': 'RM', 'PHP': '₱', 'IDR': 'Rp', 'VND': '₫', 'BRL': 'R$',
                'MXN': 'MX$', 'RUB': '₽', 'ZAR': 'R', 'AED': 'د.إ', 'SAR': '﷼',
                'TRY': '₺', 'SEK': 'kr', 'NOK': 'kr', 'DKK': 'kr', 'PLN': 'zł',
                'CZK': 'Kč', 'HUF': 'Ft', 'ILS': '₪', 'TWD': 'NT$', 'PKR': '₨',
                'BDT': '৳', 'LKR': 'Rs', 'EGP': 'E£', 'NGN': '₦', 'KES': 'KSh',
                'GHS': 'GH₵', 'ARS': 'AR$', 'CLP': 'CL$', 'COP': 'CO$', 'PEN': 'S/'
            };
            
            const symbol = symbols[currencyCode?.toUpperCase()] || (currencyCode ? currencyCode + ' ' : '');
            
            // Format amount with proper separators
            // First format with standard separators, then replace with custom ones
            const tempFormatted = amount.toLocaleString('en-US', {
                minimumFractionDigits: decimalPlaces,
                maximumFractionDigits: decimalPlaces
            });
            // Replace thousand separator
            const formattedAmount = tempFormatted
                .split(',').join('__THOUSAND__')
                .split('.').join('__DECIMAL__')
                .replace(/__THOUSAND__/g, thousandSeparator)
                .replace(/__DECIMAL__/g, decimalSeparator);
            
            // Placement must match PHP yatra_format_price() exactly: the Settings
            // UI uses left / right / left_space / right_space; legacy values are
            // before (= left_space) and after (= right_space). Only *_space adds a
            // space, so a "left" setting renders "$208.35", not "$ 208.35".
            let pos = String(currencyPosition || '').toLowerCase().trim();
            if (pos === 'before') {
                pos = 'left_space';
            } else if (pos === 'after') {
                pos = 'right_space';
            }
            if (['left', 'right', 'left_space', 'right_space'].indexOf(pos) === -1) {
                pos = 'left_space';
            }

            if (pos === 'right') {
                return formattedAmount + symbol;
            }
            if (pos === 'right_space') {
                return formattedAmount + ' ' + symbol;
            }
            if (pos === 'left') {
                return symbol + formattedAmount;
            }
            return symbol + ' ' + formattedAmount;
        }

        /**
         * Build JSON body for /booking/summary (payment method, travelers, services).
         * Keeps sidebar + window.yatraBookingSummary aligned with Pro flexible payments.
         */
        function buildPricingSummaryPayload() {
            const payload = {};
            const pm = $('input[name="payment_method"]:checked').val();
            if (pm) {
                payload.payment_method = pm;
            }
            const travelDate = $('#travel-date').val() || $('input[name="travel_date"]').first().val();
            if (travelDate) {
                payload.travel_date = travelDate;
            }
            const depTime = $('input[name="departure_time"]').first().val();
            if (depTime) {
                payload.departure_time = depTime;
            }
            if ($('.yatra-qty-input[data-category-id]').length) {
                const travelerCounts = {};
                $('.yatra-qty-input[data-category-id]').each(function() {
                    const catId = $(this).data('category-id');
                    travelerCounts[catId] = parseInt($(this).val(), 10) || 0;
                });
                payload.traveler_counts = travelerCounts;
            }
            const serviceIds = [];
            $('#yatra-additional-services input[type="checkbox"]:checked').each(function() {
                const id = parseInt($(this).closest('.yatra-service-item').data('service-id'), 10);
                if (!Number.isNaN(id)) {
                    serviceIds.push(id);
                }
            });
            if (serviceIds.length) {
                payload.additional_services = serviceIds;
            }
            // Accommodation option / travel insurance answer (3.3).
            const accommodation = $('input[name="accommodation"]:checked').val();
            if (accommodation) {
                payload.accommodation = accommodation;
            }
            const insurance = $('input[name="travel_insurance"]:checked').val();
            if (insurance) {
                payload.travel_insurance = insurance;
            }
            const pricingType = $('#yatra-summary-pricing').data('pricing-type');
            if (pricingType) {
                payload.pricing_type = pricingType;
            }
            // Carry the page URL's booking_token into the summary refresh so
            // the REST controller can rehydrate the session from the matching
            // transient when PHPSESSID isn't carried into REST scope. Without
            // this, /booking/summary returns 400 "No active booking session
            // found." on every recalculation.
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) payload.booking_token = tok;
            } catch (e) { /* URLSearchParams unavailable — skip */ }
            return payload;
        }

        /**
         * Update pay button label and amount (offline gateways still show amount due for deposit/partial).
         */
        function updateCheckoutButtonState() {
            const $buttonText = $('#pay-button-text');
            const $payAmount = $('#pay-amount');
            const gateway = $('input[name="payment_gateway"]:checked').val() || 'pay_later';
            const offlineGateways = ['pay_later', 'bank_transfer', 'cheque'];
            // Deferred methods (e.g. Pro's "Pay by invoice") take no payment now either.
            const isOffline = offlineGateways.includes(gateway)
                || String($('input[name="payment_gateway"]:checked').attr('data-deferred') || '') === '1';
            const paymentMethod = $('input[name="payment_method"]:checked').val() || 'full';
            const summary = window.yatraBookingSummary || {};
            let due = parseFloat(summary.amountDue);
            const total = parseFloat(summary.totalAmount);
            if (Number.isNaN(due)) {
                due = parseFloat($form.attr('data-payment-due')) || 0;
            }
            let totalSafe = total;
            if (Number.isNaN(totalSafe)) {
                totalSafe = parseFloat($form.attr('data-payment-due')) || 0;
            }
            const flexDue = paymentMethod === 'deposit' || paymentMethod === 'partial';
            // Other bookings paid with this checkout (Yatra Pro's cart): their
            // amounts are fixed server-side and added to what the button shows.
            const linkedAmount = parseFloat($form.attr('data-linked-amount')) || 0;
            if (linkedAmount > 0) {
                due += linkedAmount;
                totalSafe += linkedAmount;
            }

            if (isOffline) {
                $buttonText.text(window.yatraBookingData?.i18n?.complete_booking || __('Complete Booking', 'yatra'));
                const showAmount = flexDue ? due : totalSafe;
                if (showAmount > 0) {
                    $payAmount.text(formatCurrency(showAmount, currency)).show();
                } else {
                    $payAmount.hide();
                }
            } else {
                $buttonText.text(window.yatraBookingData?.i18n?.pay_now || __('Pay Now', 'yatra'));
                const payVal = flexDue && due > 0 ? due : totalSafe;
                if (payVal > 0) {
                    $payAmount.text(formatCurrency(payVal, currency)).show();
                } else {
                    $payAmount.hide();
                }
            }
        }

        /**
         * Add a new traveler form dynamically
         */
        function addTravelerForm(index) {
            const $container = $('#yatra-travelers-container');
            
            // Get field configuration from the first traveler form
            const $firstTraveler = $container.find('.yatra-traveler-form').first();
            if (!$firstTraveler.length) return;
            
            // Clone the first traveler form
            const $newTraveler = $firstTraveler.clone();

            // Additional travelers are never the lead, so drop any fields the
            // operator marked "Lead traveler only" (data-applies-to="lead").
            // Traveler 1 is rendered server-side with these; clones must not
            // carry them. ('all'/unset fields stay.)
            $newTraveler.find('[data-applies-to="lead"]').remove();

            // Update index references
            $newTraveler.attr('data-traveler-index', index);
            $newTraveler.find('.yatra-traveler-title').text(
                /* translators: %d: traveler sequence number. */
                sprintf(__('Traveler %d', 'yatra'), index)
            );
            
            // Add "Additional traveler" note. The class wrapper is
            // markup (not translatable); only the visible label runs
            // through __() so translators see a clean msgid in the
            // pot rather than HTML noise.
            if (!$newTraveler.find('.yatra-traveler-note').length) {
                $newTraveler.find('.yatra-traveler-header').append(
                    '<span class="yatra-traveler-note">' + __('Additional traveler', 'yatra') + '</span>'
                );
            }
            
            // Update all field IDs and names
            $newTraveler.find('input, select, textarea').each(function() {
                const $field = $(this);
                const oldId = $field.attr('id');
                const oldName = $field.attr('name');
                
                if (oldId) {
                    // Replace traveler-1- with traveler-{index}-
                    const newId = oldId.replace(/traveler-\d+-/, 'traveler-' + index + '-');
                    $field.attr('id', newId);
                }
                
                if (oldName) {
                    // Replace travelers[1] with travelers[{index}]
                    const newName = oldName.replace(/travelers\[\d+\]/, 'travelers[' + index + ']');
                    $field.attr('name', newName);
                }
                
                // Clear values
                $field.val('');
                $field.removeClass('error');
            });
            
            // Update associated labels
            $newTraveler.find('label').each(function() {
                const $label = $(this);
                const forAttr = $label.attr('for');
                if (forAttr) {
                    const newFor = forAttr.replace(/traveler-\d+-/, 'traveler-' + index + '-');
                    $label.attr('for', newFor);
                }
            });
            
            $container.append($newTraveler);
        }

        /**
         * Remove the last traveler form
         */
        function removeTravelerForm(index) {
            const $container = $('#yatra-travelers-container');
            $container.find(`.yatra-traveler-form[data-traveler-index="${index}"]`).remove();
        }

        /**
         * Convert FormData to nested object structure
         */
        function formDataToObject(formData) {
            const obj = {};

            for (const [key, value] of formData.entries()) {
                // Handle array notation like travelers[1][first_name]
                const matches = key.match(/^([^\[]+)(?:\[([^\]]*)\])?(?:\[([^\]]*)\])?$/);

                if (matches) {
                    const [, base, index, field] = matches;

                    if (index !== undefined && field !== undefined) {
                        // Array of objects: travelers[1][first_name]
                        if (!obj[base]) obj[base] = {};
                        if (!obj[base][index]) obj[base][index] = {};
                        obj[base][index][field] = value;
                    } else if (index !== undefined) {
                        // Array notation. PHP/HTML produces two flavours:
                        //   items[0], items[1]  → keyed indices
                        //   items[]             → push to end (multi-checkbox)
                        // The empty-string variant is what `<input name="additional_services[]">`
                        // sends when several checkboxes are selected. Previously
                        // we did `obj[base][""] = value` which silently overwrote
                        // on each entry and JSON-serialised to `[]` — so the
                        // server saw no selected services, even when boxes were
                        // checked.
                        if (!obj[base]) obj[base] = [];
                        if (index === '') {
                            obj[base].push(value);
                        } else {
                            obj[base][index] = value;
                        }
                    } else {
                        // Simple key
                        obj[key] = value;
                    }
                } else {
                    obj[key] = value;
                }
            }
            
            // Convert travelers object to array
            if (obj.travelers && typeof obj.travelers === 'object') {
                obj.travelers = Object.values(obj.travelers);
            }
            
            return obj;
        }

        /**
         * Validate form before submission
         */
        function validateForm() {
            if (isRemainingPayment) {
                return true;
            }

            let isValid = true;
            const errors = [];
            
            // Remove previous error states
            $form.find('.error').removeClass('error');
            $('.yatra-form-error').remove();
            
            // Validate all required fields
            $form.find('input[required], select[required], textarea[required]').each(function() {
                const $field = $(this);
                const type = ($field.attr('type') || '').toLowerCase();

                // Checkbox/radio: .val() returns the value attribute regardless of
                // checked state, so an unchecked required box would wrongly pass.
                // Test the checked state instead.
                let invalid;
                if (type === 'radio' && $field.attr('name')) {
                    // A radio group is answered when any radio of the group is checked.
                    const groupName = String($field.attr('name')).replace(/["\\]/g, '\\$&');
                    invalid = $form.find('input[type="radio"][name="' + groupName + '"]:checked').length === 0;
                } else if (type === 'checkbox' || type === 'radio') {
                    invalid = !$field.is(':checked');
                } else {
                    const value = $field.val();
                    invalid = !value || value.trim() === '';
                }

                if (invalid) {
                    isValid = false;
                    $field.addClass('error');
                    let label = $field.closest('.yatra-form-group').find('label').text().replace('*', '').trim();
                    if (!label) {
                        label = $field.closest('.yatra-booking-section').find('.yatra-section-title').first().text().trim();
                    }
                    const requiredMessage = sprintf(
                        /* translators: %s: form field label. */
                        __('%s is required', 'yatra'),
                        label
                    );
                    if (errors.indexOf(requiredMessage) === -1) {
                        errors.push(requiredMessage);
                    }
                }
            });
            
            // Validate email format
            const emailFields = $form.find('input[type="email"]');
            emailFields.each(function() {
                const $field = $(this);
                const value = $field.val();
                if (value && !isValidEmail(value)) {
                    isValid = false;
                    $field.addClass('error');
                    errors.push(__('Please enter a valid email address', 'yatra'));
                }
            });
            
            // Validate terms checkbox
            if (!$('input[name="accept_terms"]').is(':checked')) {
                isValid = false;
                errors.push(__('Please accept the Terms and Conditions', 'yatra'));
            }
            
            // Validate privacy checkbox
            if (!$('input[name="accept_privacy"]').is(':checked')) {
                isValid = false;
                errors.push(__('Please accept the Privacy Policy', 'yatra'));
            }
            
            if (!isValid && errors.length > 0) {
                showFormError(errors[0]);
            }
            
            return isValid;
        }

        /**
         * Validate email format
         */
        function isValidEmail(email) {
            return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
        }

        /**
         * Show form error message
         */
        function showFormError(message) {
            const $errorContainer = $('#yatra-booking-form-errors');
            if ($errorContainer.length) {
                $errorContainer.html('<div class="yatra-form-error" role="alert">' + message + '</div>');
                $('html, body').animate({ scrollTop: $errorContainer.offset().top - 100 }, 300);
            } else {
                alert(message);
            }
        }

        /**
         * Show success message
         * @param {string} message
         * @param {string} reference
         * @param {{ heading?: string, footerHtml?: string, iconColor?: string }|undefined} opts
         */
        function showSuccessMessage(message, reference, opts) {
            opts = opts || {};
            const heading = opts.heading || __('Booking Confirmed!', 'yatra');
            const iconColor = opts.iconColor || '#22c55e';
            const confirmationEmailText = __('A confirmation email has been sent to your email address.', 'yatra');
            const footerHtml = opts.footerHtml !== undefined
                ? opts.footerHtml
                : '<p style="margin-top: 24px; color: #6b7280;">' + confirmationEmailText + '</p>';
            const referenceText = sprintf(
                /* translators: %s: booking reference number. */
                __('Reference: %s', 'yatra'),
                reference
            );
            const $success = $('<div class="yatra-booking-success" style="text-align: center; padding: 60px 20px;">' +
                '<svg style="width: 80px; height: 80px; color: ' + iconColor + '; margin-bottom: 24px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
                '<circle cx="12" cy="12" r="10"></circle><polyline points="9,12 12,15 16,10"></polyline></svg>' +
                '<h2 style="font-size: 28px; margin-bottom: 12px; color: #111827;">' + heading + '</h2>' +
                '<p style="font-size: 18px; color: #6b7280; margin-bottom: 8px;">' + message + '</p>' +
                '<p style="font-size: 16px; color: #111827; font-weight: 600;">' + referenceText + '</p>' +
                footerHtml +
                '</div>');

            // The booking-form header ("Complete Your Booking" + subtitle) is a
            // SIBLING of the form, not inside it — replacing the form alone left
            // that header showing above the confirmation. Hide it so the success
            // screen doesn't repeat the booking-form heading.
            $form.siblings('.yatra-booking-header').hide();
            $form.html($success);
        }

        // =====================
        // Event Handlers
        // =====================
        
        // Dropdown toggle for traveler selector
        $(document).on('click', '.yatra-booking-participants-select', function(e) {
            // Don't toggle if clicking on buttons or inputs inside
            if ($(e.target).closest('.yatra-qty-btn, .yatra-qty-input, .yatra-quantity-controls').length) {
                return;
            }
            
            const $select = $(this);
            const wasActive = $select.hasClass('active');
            
            // Close all dropdowns first
            $('.yatra-booking-participants-select').removeClass('active');
            
            // Toggle this one
            if (!wasActive) {
                $select.addClass('active');
            }
        });
        
        // Close dropdown when clicking outside
        $(document).on('click', function(e) {
            if (!$(e.target).closest('.yatra-booking-participants-select').length) {
                $('.yatra-booking-participants-select').removeClass('active');
            }
        });

        // Quantity selector for regular pricing (dropdown style)
        $(document).on('click', '.yatra-qty-btn[data-field="travelers"]', function(e) {
            e.preventDefault();
            e.stopPropagation();
            
            const $btn = $(this);
            const $input = $('#number-of-travelers');
            let currentValue = parseInt($input.val()) || 1;
            const min = window.yatraNumOr($input.attr('min'), 1);
            const max = window.yatraNumOr($input.attr('max'), 20);

            if ($btn.hasClass('yatra-qty-plus')) {
                if (currentValue < max) {
                    currentValue++;
                    addTravelerForm(currentValue);
                }
            } else if ($btn.hasClass('yatra-qty-minus')) {
                if (currentValue > min) {
                    removeTravelerForm(currentValue);
                    currentValue--;
                }
            }

            $input.val(currentValue);
            
            // Update button disabled states
            $btn.closest('.yatra-quantity-controls').find('.yatra-qty-minus').prop('disabled', currentValue <= min);
            $btn.closest('.yatra-quantity-controls').find('.yatra-qty-plus').prop('disabled', currentValue >= max);
            
            updateBookingSession();
        });
        
        // Quantity selector for traveler-based category pricing (dropdown style)
        $(document).on('click', '.yatra-qty-btn[data-category]', function(e) {
            e.preventDefault();
            e.stopPropagation();
            
            const $btn = $(this);
            const $row = $btn.closest('.yatra-quantity-row');
            const $input = $row.find('.yatra-qty-input');
            let currentValue = parseInt($input.val()) || 0;
            const min = window.yatraNumOr($input.attr('min'), 0);
            const max = window.yatraNumOr($input.attr('max'), 20);

            if ($btn.hasClass('yatra-qty-plus')) {
                if (currentValue < max) {
                    currentValue++;
                }
            } else if ($btn.hasClass('yatra-qty-minus')) {
                if (currentValue > min) {
                    currentValue--;
                }
            }

            $input.val(currentValue);
            
            // Update button disabled states
            $row.find('.yatra-qty-minus').prop('disabled', currentValue <= min);
            $row.find('.yatra-qty-plus').prop('disabled', currentValue >= max);
            
            // Update traveler forms based on total count
            updateTravelerFormsForCategories();
            
            // Update travelers display text immediately
            updateTravelersDisplayText();

            
            updateBookingSession();
        });
        
        /**
         * Update traveler forms based on category selections
         */
        function updateTravelerFormsForCategories() {
            const targetCount = getTravelerCount();
            const currentFormCount = $('.yatra-traveler-form').length;
            
            if (targetCount > currentFormCount) {
                // Add forms
                for (let i = currentFormCount + 1; i <= targetCount; i++) {
                    addTravelerForm(i);
                }
            } else if (targetCount < currentFormCount && targetCount > 0) {
                // Remove forms
                for (let i = currentFormCount; i > targetCount; i--) {
                    removeTravelerForm(i);
                }
            }
        }
        
        /**
         * Update booking session with new traveler counts
         * This ensures checkout/confirmation reflects the updated travelers
         */
        function updateBookingSession() {
            const sessionPayload = {
                travelers: getTravelerCount()
            };
            
            // Add traveler_counts for category-based pricing
            if (isTravelerBasedPricing()) {
                const travelerCounts = {};
                $('.yatra-qty-input[data-category-id]').each(function() {
                    const categoryId = $(this).data('category-id');
                    const count = parseInt($(this).val()) || 0;
                    if (categoryId !== undefined) {
                        travelerCounts[categoryId] = count;
                    }
                });
                sessionPayload.traveler_counts = travelerCounts;
            }
            
            // Update session via REST API (needs session cookie, but no nonce)
            const { base: restBase, isPlain } = getRestBase();
            const siteBase = (window.yatraBookingData?.siteUrl || window.location.origin || '').replace(/\/$/, '');
            let sessionUrl;
            if (isPlain) {
                sessionUrl = `${siteBase}/?rest_route=/yatra/v1/booking/session`;
            } else if (restBase.includes('/yatra/v1')) {
                sessionUrl = `${restBase}/booking/session`;
            } else {
                sessionUrl = `${restBase}/yatra/v1/booking/session`;
            }

            fetch(sessionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                body: JSON.stringify(sessionPayload)
            })
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    console.warn('Failed to update booking session:', data.message);
                    return;
                }
                schedulePricingSummaryRefresh();
            })
            .catch(error => {
                console.error('Error updating booking session:', error);
            });
        }

        // Initial summary figures from server-rendered sidebar (before any AJAX)
        if (!isRemainingPayment) {
            const $sbInit = $('.yatra-booking-summary').first();
            if ($sbInit.length) {
                const t = parseFloat($sbInit.attr('data-summary-total'));
                const du = parseFloat($sbInit.attr('data-summary-due'));
                window.yatraBookingSummary = {
                    totalAmount: Number.isNaN(t) ? null : t,
                    amountDue: Number.isNaN(du) ? null : du,
                    amountPaid: 0
                };
            }
            updateCheckoutButtonState();
            // Other trips paid with this checkout: their amount due now depends
            // on the payment method shown by default — fetch it once.
            if ((parseFloat($form.attr('data-linked-amount')) || 0) > 0 && typeof schedulePricingSummaryRefresh === 'function') {
                schedulePricingSummaryRefresh();
            }
        }

        $(document).on('change', 'input[name="payment_method"]', function() {
            schedulePricingSummaryRefresh();
        });

        // Update when gateway changes
        $('input[name="payment_gateway"]').on('change', function() {
            
            // Show gateway-specific info
            const gateway = $(this).val();
            const $gatewayInfo = $('#yatra-gateway-info');
            const $gatewayDetails = $('#yatra-gateway-details');
            
            const gatewayMessages = {
                'pay_later': '<p>' + __('Your booking will be reserved. Full payment is required before the trip date.', 'yatra') + '</p>',
                'bank_transfer': '<p>' + __('After completing your booking, you will receive bank details via email. Your booking will be confirmed once payment is received.', 'yatra') + '</p>',
                'stripe': '<p>' + __('You will be securely redirected to complete your payment with credit or debit card.', 'yatra') + '</p>',
                'paypal': '<p>' + __('You will be redirected to PayPal to complete your payment securely.', 'yatra') + '</p>',
                'razorpay': '<p>' + __('You will be redirected to Razorpay to complete your payment.', 'yatra') + '</p>',
                'esewa': '<p>' + __('You will be redirected to eSewa to complete your payment.', 'yatra') + '</p>',
                'khalti': '<p>' + __('You will be redirected to Khalti to complete your payment.', 'yatra') + '</p>',
            };
            
            if (gatewayMessages[gateway] && $gatewayDetails.length) {
                $gatewayDetails.html(gatewayMessages[gateway]);
                $gatewayInfo.show();
            } else if ($gatewayInfo.length) {
                $gatewayInfo.hide();
            }

            updateCheckoutButtonState();

            // Toggle gateway-specific content containers
            $('.yatra-gateway-extra').removeClass('active');
            const $gatewayExtra = $('#yatra-gateway-extra-' + gateway);
            // Only show if it has content (children elements)
            if ($gatewayExtra.length && $gatewayExtra.children().length > 0) {
                $gatewayExtra.addClass('active');
            }
        });

        // Ensure default-selected gateway shows its content on load
        const $defaultGateway = $('input[name="payment_gateway"]:checked');
        if ($defaultGateway.length) {
            $defaultGateway.trigger('change');
        }

        /**
         * ============================================
         * CENTRALIZED PAYMENT GATEWAY HOOK SYSTEM
         * ============================================
         * 
         * Events:
         * - yatra_booking_submit: Fired when form is submitted, gateways can intercept
         * - yatra_payment_response: Fired when server responds with payment data
         * - yatra_payment_success: Fired when payment completes successfully
         * - yatra_payment_failed: Fired when payment fails
         * - yatra_payment_cancelled: Fired when user cancels payment
         */
        
        // Store for registered gateway handlers
        window.yatraPaymentGateways = window.yatraPaymentGateways || {};
        
        /**
         * Register a payment gateway handler
         * @param {string} gatewayId - Gateway identifier (e.g., 'stripe', 'razorpay')
         * @param {object} handler - Handler object with methods: canHandle, handlePayment
         */
        window.yatraRegisterPaymentGateway = function(gatewayId, handler) {
            
            window.yatraPaymentGateways[gatewayId] = handler;
        };
        
        /**
         * "Check your email" screen for a booking held until the guest verifies.
         * @param {{ message?: string, data?: { reference?: string, email?: string } }} response
         */
        function showEmailVerificationScreen(response) {
            const data = response.data || {};
            const reference = data.reference || __('N/A', 'yatra');
            const email = data.email || '';
            showSuccessMessage(
                response.message || __("We've sent a verification email. Click the link to complete your booking.", 'yatra'),
                reference,
                {
                    heading: __('Check your email', 'yatra'),
                    iconColor: '#2563eb',
                    footerHtml:
                        '<p style="margin-top: 20px; color: #374151;">' +
                        __('We sent a verification link to:', 'yatra') +
                        ' <strong>' + (email || __('your email', 'yatra')) + '</strong>' +
                        '</p>' +
                        '<p style="margin-top: 12px; color: #6b7280; font-size: 14px;">' +
                        __("Didn't see it? Check your spam folder. The link expires in 48 hours.", 'yatra') +
                        '</p>'
                }
            );
        }

        // Card gateways (Stripe) post the booking themselves; they hand the
        // verification reply back here so the guest sees the same screen.
        document.addEventListener('yatra_email_verification_required', function (e) {
            showEmailVerificationScreen((e && e.detail) || {});
        });

        /**
         * Handle payment response from server
         */
        function handlePaymentResponse(response, originalBtnHtml) {



            if (!response.success) {
                const errMsg = response.message || __('An error occurred. Please try again.', 'yatra');
                showFormError(errMsg);
                $submitBtn.prop('disabled', false).html(originalBtnHtml);
                return;
            }

            // Guest email verification path — booking is held in
            // pending_verification until the customer clicks the
            // magic link in their inbox. Render a "check your email"
            // success screen and DO NOT redirect to payment.
            if (response.code === 'email_verification_required') {
                showEmailVerificationScreen(response);
                return;
            }

            const data = response.data || {};

            if (data.waitlist) {
                const reference = data.reference || __('N/A', 'yatra');
                showSuccessMessage(
                    response.message || __("You're on the waitlist for this departure.", 'yatra'),
                    reference,
                    {
                        heading: __("You're on the waitlist", 'yatra'),
                        iconColor: '#ca8a04',
                        footerHtml: '<p style="margin-top: 24px; color: #6b7280;">' + __('We will contact you if a space opens up.', 'yatra') + '</p>'
                    }
                );
                return;
            }
            
            
            // Check for redirect URLs first (PayPal, eSewa, Khalti, etc.)
            if (data.payment_url) {
                
                window.location.href = data.payment_url;
                return;
            }
            
            if (data.redirect_url && !data.requires_action) {
                
                window.location.href = data.redirect_url;
                return;
            }
            
            // Check for client-side payment actions (Stripe, Razorpay, Square, etc.)
            if (data.requires_action) {
                
                
                // Dispatch unified payment event
                const paymentEvent = new CustomEvent('yatra_payment_response', {
                    detail: {
                        ...data,
                        originalBtnHtml,
                        resetButton: () => $submitBtn.prop('disabled', false).html(originalBtnHtml)
                    }
                });
                document.dispatchEvent(paymentEvent);
                
                // Setup failure/cancel listeners
                const cleanup = () => {
                    document.removeEventListener('yatra_payment_failed', onFailed);
                    document.removeEventListener('yatra_payment_cancelled', onCancelled);
                };
                const onFailed = (e) => {
                    showFormError(e.detail?.error || __('Payment failed. Please try again.', 'yatra'));
                    $submitBtn.prop('disabled', false).html(originalBtnHtml);
                    cleanup();
                };
                const onCancelled = () => {
                    $submitBtn.prop('disabled', false).html(originalBtnHtml);
                    cleanup();
                };
                document.addEventListener('yatra_payment_failed', onFailed, { once: true });
                document.addEventListener('yatra_payment_cancelled', onCancelled, { once: true });
                return;
            }
            
            // Default: show success message
            const reference = data.reference || __('N/A', 'yatra');
            showSuccessMessage(response.message || __('Success!', 'yatra'), reference);
        }

        // Form submission - using FormData API
        $form.on('submit', function(e) {
            e.preventDefault();
            
            // Validate form
            if (!validateForm()) {
                return;
            }

            const originalBtnHtml = $submitBtn.html();
            const selectedGateway = $('input[name="payment_gateway"]:checked').val();
            
            // Collect form data using FormData API
            const formData = new FormData(this);
            
            // Convert to structured object
            const bookingData = formDataToObject(formData);
            const summary = window.yatraBookingSummary || {};
            
            // Add checkbox values explicitly (unchecked checkboxes aren't in FormData)
            bookingData.accept_terms = $('input[name="accept_terms"]').is(':checked');
            bookingData.accept_privacy = $('input[name="accept_privacy"]').is(':checked');
            bookingData.subscribe_newsletter = $('input[name="subscribe_newsletter"]').is(':checked');
            bookingData.payment_due = parseFloat($form.attr('data-payment-due')) || window.yatraBookingData?.paymentDue || null;
            // The pay button uses a fallback chain (summary.totalAmount → data-summary-total
            // attribute → data-payment-due) so it can show "$279" even before the async
            // pricing refresh populates `summary.totalAmount`. The submit path must walk
            // the same chain — otherwise the button label and the request body disagree
            // and BookingService rejects with "Total amount must be greater than zero."
            const $summaryEl = $('.yatra-booking-summary').first();
            const resolveAmount = (preferred, attr) => {
                const n = Number(preferred);
                if (Number.isFinite(n) && n > 0) return n;
                const a = parseFloat($summaryEl.attr(attr));
                if (Number.isFinite(a) && a > 0) return a;
                return null;
            };
            bookingData.total_amount =
                resolveAmount(summary.totalAmount, 'data-summary-total') ??
                resolveAmount(summary.amountDue, 'data-summary-due') ??
                (parseFloat($form.attr('data-payment-due')) || null);
            bookingData.amount_due =
                resolveAmount(summary.amountDue, 'data-summary-due') ??
                (parseFloat($form.attr('data-payment-due')) || null);
            bookingData.amount_paid = summary.amountPaid ?? null;
            bookingData.currency = window.yatraBookingData?.currency || bookingData.currency || $('input[name="currency"]').val() || 'USD';
            // Carry the booking_token from the page URL into the REST request.
            // Without this the server's `create_booking` cannot rehydrate the
            // PHP session for the user (REST runs in a separate request and
            // PHPSESSID propagation isn't guaranteed). Server falls back to
            // looking up the transient by this token to recover `traveler_counts`,
            // `pricing_type`, `price_types` — without those, `calculatePricing`
            // returns 0 for `traveler_based` trips and the booking gets
            // rejected with "Total amount must be greater than zero."
            try {
                const urlToken = new URLSearchParams(window.location.search).get('booking_token');
                if (urlToken) {
                    bookingData.booking_token = urlToken;
                }
            } catch (e) { /* URLSearchParams missing — ignore */ }

            // Dispatch unified booking submit event - gateways can intercept
            const submitEvent = new CustomEvent('yatra_booking_submit', {
                detail: {
                    gateway: selectedGateway,
                    form: this,
                    bookingData,
                    submitButton: $submitBtn[0],
                    originalBtnHtml,
                    // Helper to proceed with default submission
                    proceedWithSubmission: () => submitBookingToServer(bookingData, originalBtnHtml)
                },
                cancelable: true
            });
            
            
            const shouldProceed = document.dispatchEvent(submitEvent);
            
            // If event was not cancelled, proceed with server submission
            if (shouldProceed) {
                submitBookingToServer(bookingData, originalBtnHtml);
            }
        });
        
        /**
         * Submit booking to server
         */
        function submitBookingToServer(bookingData, originalBtnHtml) {
            // reCAPTCHA v3: attach a token when the booking form is protected,
            // then run the real submit. Wraps every call path (direct submit and
            // the gateway `proceedWithSubmission` hook). No-op unless the operator
            // opted booking into reCAPTCHA (off by default), so payment flows are
            // unchanged otherwise.
            const yatraRc = window.yatraRecaptcha;
            if (yatraRc && yatraRc.protects && yatraRc.protects('booking') && !bookingData.recaptcha_token) {
                yatraRc.execute('booking').then(function (recaptchaToken) {
                    if (recaptchaToken) { bookingData.recaptcha_token = recaptchaToken; }
                    submitBookingToServerInner(bookingData, originalBtnHtml);
                });
                return;
            }
            submitBookingToServerInner(bookingData, originalBtnHtml);
        }

        function submitBookingToServerInner(bookingData, originalBtnHtml) {
            const { base: restBase, isPlain } = getRestBase();
            const siteBase = (window.yatraBookingData?.siteUrl || window.location.origin || '').replace(/\/$/, '');
            let createUrl;
            if (isPlain) {
                createUrl = `${siteBase}/?rest_route=/yatra/v1/booking/create`;
            } else if (restBase.includes('/yatra/v1')) {
                createUrl = `${restBase}/booking/create`;
            } else {
                createUrl = `${restBase}/yatra/v1/booking/create`;
            }

            // Show loading state
            $submitBtn.prop('disabled', true).html(
                '<svg class="animate-spin" style="display: inline-block; width: 20px; height: 20px; margin-right: 8px; animation: spin 1s linear infinite;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
                '<circle cx="12" cy="12" r="10" stroke-dasharray="32" stroke-dashoffset="12"></circle></svg>' +
                '<span>' + __('Processing...', 'yatra') + '</span>'
            );

            // CSRF protection — the booking REST endpoint's
            // permission_callback intentionally bypasses WP's default
            // cookie/nonce check (so guests can hit it at all). The
            // server validates this booking-scoped action nonce
            // instead. Falls back to the hidden form field on the
            // booking page when the localized var isn't present (e.g.
            // older cached scripts).
            const bookingNonce = window.yatraBookingData?.bookingNonce
                || $('input[name="yatra_booking_nonce"]').val()
                || '';

            fetch(createUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                    'X-Yatra-Booking-Nonce': bookingNonce
                },
                credentials: 'same-origin',
                body: JSON.stringify(bookingData)
            })
            .then(response => response.json())
            .then(response => handlePaymentResponse(response, originalBtnHtml))
            .catch(error => {
                console.error('Error:', error);
                showFormError(__('An error occurred. Please try again.', 'yatra'));
                $submitBtn.prop('disabled', false).html(originalBtnHtml);
            });
        }
        
        // Toggle coupon form visibility
        $('#yatra-coupon-toggle-btn').on('click', function() {
            const $form = $('#yatra-coupon-form');
            const $chevron = $(this).find('.yatra-coupon-chevron');
            
            if ($form.is(':visible')) {
                $form.slideUp(200);
                $chevron.css('transform', 'rotate(0deg)');
            } else {
                $form.slideDown(200);
                $chevron.css('transform', 'rotate(180deg)');
                // Focus the input field
                setTimeout(() => $('#yatra-coupon-code').focus(), 200);
            }
        });
        
        // Apply coupon
        $('#yatra-apply-coupon').on('click', function() {
            applyCoupon();
        });
        
        // Apply coupon on Enter key
        $('#yatra-coupon-code').on('keypress', function(e) {
            if (e.which === 13) {
                e.preventDefault();
                applyCoupon();
            }
        });
        
        // Remove coupon
        $('#yatra-remove-coupon').on('click', function() {
            removeCoupon();
        });

        function applyCoupon() {
            const code = $('#yatra-coupon-code').val().trim().toUpperCase();
            const $btn = $('#yatra-apply-coupon');
            const $message = $('#yatra-coupon-message');
            
            if (!code) {
                showCouponMessage(__('Please enter a coupon code.', 'yatra'), 'error');
                return;
            }
            
            // Show loading state
            $btn.prop('disabled', true).text(__('Applying...', 'yatra'));
            $message.hide();
            
            // Carry booking_token so the REST endpoint can rehydrate the
            // session in contexts where PHPSESSID isn't passed through —
            // same pattern as the service-toggle and summary refresh.
            const couponPayload = { code: code };
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) couponPayload.booking_token = tok;
            } catch (e) { /* URLSearchParams unavailable — skip */ }

            fetch(apiUrl + '/booking/coupon/apply', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                credentials: 'same-origin',
                body: JSON.stringify(couponPayload)
            })
            .then(response => response.json())
            .then(response => {
                $btn.prop('disabled', false).text(__('Apply', 'yatra'));
                
                if (response.success) {
                    appliedCoupon = response.data;
                    
                    // Hide the form and show applied coupon
                    $('#yatra-coupon-form').hide();
                    $('#yatra-coupon-toggle-btn').hide();
                    
                    // Show applied coupon display
                    const $applied = $('#yatra-applied-coupon');
                    $applied.find('.yatra-coupon-code-display').text(response.data.code);
                    $applied.find('.yatra-coupon-discount').text('-' + response.data.discount_formatted);
                    $applied.show();
                    
                    // Update price display
                    updatePriceWithDiscount(response.data);
                    
                    showCouponMessage(response.message, 'success');
                } else {
                    showCouponMessage(response.message || __('Invalid coupon code.', 'yatra'), 'error');
                }
            })
            .catch(error => {
                console.error('Coupon error:', error);
                $btn.prop('disabled', false).text(__('Apply', 'yatra'));
                showCouponMessage(__('An error occurred. Please try again.', 'yatra'), 'error');
            });
        }
        
        function removeCoupon() {
            const $btn = $('#yatra-remove-coupon');
            
            $btn.prop('disabled', true);
            
            const removePayload = {};
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) removePayload.booking_token = tok;
            } catch (e) { /* URLSearchParams unavailable — skip */ }

            fetch(apiUrl + '/booking/coupon/remove', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                credentials: 'same-origin',
                body: JSON.stringify(removePayload)
            })
            .then(response => response.json())
            .then(response => {
                $btn.prop('disabled', false);
                
                if (response.success) {
                    appliedCoupon = null;
                    
                    // Hide applied coupon and show toggle button
                    $('#yatra-applied-coupon').hide();
                    $('#yatra-coupon-toggle-btn').show();
                    $('#yatra-coupon-code').val('');
                    $('#yatra-coupon-message').hide();
                    
                    // Refresh pricing summary via AJAX
                    refreshPricingSummary();
                }
            })
            .catch(error => {
                console.error('Remove coupon error:', error);
                $btn.prop('disabled', false);
            });
        }
        
        function showCouponMessage(message, type) {
            const $message = $('#yatra-coupon-message');
            $message.removeClass('success error').addClass(type);
            $message.text(message).show();
            
            // Auto-hide success messages
            if (type === 'success') {
                setTimeout(() => $message.fadeOut(), 3000);
            }
        }
        
        function applySummaryResponse(response) {
            if (!response.success || !response.data) {
                return;
            }
            const d = response.data;
            if (d.pricing_html) {
                $('#yatra-summary-pricing').html(d.pricing_html);
            }
            // A coupon applied here changes the other trips' prices too.
            if (typeof d.linked_amount !== 'undefined' && $form.length) {
                $form.attr('data-linked-amount', String(parseFloat(d.linked_amount) || 0));
            }
            if (Array.isArray(d.linked_items)) {
                d.linked_items.forEach(function (item) {
                    if (item && item.id) {
                        $('[data-linked-item="' + String(item.id).replace(/[^A-Za-z0-9_-]/g, '') + '"] [data-linked-price]').text(String(item.total_formatted || ''));
                    }
                });
            }
            window.yatraBookingSummary = {
                totalAmount: typeof d.total_amount === 'number' ? d.total_amount : parseFloat(d.total_amount),
                amountDue: typeof d.amount_due === 'number' ? d.amount_due : parseFloat(d.amount_due),
                amountPaid: typeof d.amount_paid === 'number' ? d.amount_paid : parseFloat(d.amount_paid || 0) || 0
            };
            const $sb = $('.yatra-booking-summary').first();
            if ($sb.length && !Number.isNaN(window.yatraBookingSummary.totalAmount)) {
                $sb.attr('data-summary-total', String(window.yatraBookingSummary.totalAmount));
            }
            if ($sb.length && !Number.isNaN(window.yatraBookingSummary.amountDue)) {
                $sb.attr('data-summary-due', String(window.yatraBookingSummary.amountDue));
                $form.attr('data-payment-due', String(window.yatraBookingSummary.amountDue));
            }
            updateCheckoutButtonState();
        }

        function refreshPricingSummary(extraPayload) {
            const { base: restBase, isPlain } = getRestBase();
            const siteBase = (window.yatraBookingData?.siteUrl || window.location.origin || '').replace(/\/$/, '');
            let summaryUrl;
            if (isPlain) {
                summaryUrl = `${siteBase}/?rest_route=/yatra/v1/booking/summary`;
            } else if (restBase.includes('/yatra/v1')) {
                summaryUrl = `${restBase}/booking/summary`;
            } else {
                summaryUrl = `${restBase}/yatra/v1/booking/summary`;
            }

            const body = Object.assign(buildPricingSummaryPayload(), extraPayload || {});

            fetch(summaryUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                credentials: 'same-origin',
                body: JSON.stringify(body)
            })
            .then(response => response.json())
            .then(response => {
                applySummaryResponse(response);
            })
            .catch(error => {
                console.error('Error refreshing pricing summary:', error);
            });
        }

        function schedulePricingSummaryRefresh() {
            if (isRemainingPayment) {
                return;
            }
            clearTimeout(summaryDebounceTimer);
            summaryDebounceTimer = setTimeout(function() {
                refreshPricingSummary();
            }, 250);
        }
        
        function updatePriceWithDiscount(couponData) {
            // Refresh pricing summary after coupon applied
            refreshPricingSummary();
        }

        /**
         * Load existing coupon from session and display it
         */
        function loadCouponFromSession() {
            const { base: restBase, isPlain } = getRestBase();
            const siteBase = (window.yatraBookingData?.siteUrl || window.location.origin || '').replace(/\/$/, '');
            let sessionUrl;
            if (isPlain) {
                sessionUrl = `${siteBase}/?rest_route=/yatra/v1/booking/session`;
            } else if (restBase.includes('/yatra/v1')) {
                sessionUrl = `${restBase}/booking/session`;
            } else {
                sessionUrl = `${restBase}/yatra/v1/booking/session`;
            }

            // Append booking_token from the page URL so the REST endpoint can
            // rehydrate the session via transient when PHPSESSID hasn't been
            // carried over — otherwise this GET returns "No active session"
            // and we never reveal the applied-coupon UI (and its remove
            // button) after a page refresh.
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) {
                    const sep = sessionUrl.includes('?') ? '&' : '?';
                    sessionUrl = sessionUrl + sep + 'booking_token=' + encodeURIComponent(tok);
                }
            } catch (e) { /* URLSearchParams unavailable — skip */ }

            fetch(sessionUrl, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
            })
            .then(response => response.json())
            .then(response => {
                if (response.success && response.data && response.data.coupon) {
                    const coupon = response.data.coupon;
                    // Calculate discount formatted if not present
                    const discountFormatted = coupon.discount_formatted || formatCurrency(coupon.discount_amount || 0, currency);
                    
                    appliedCoupon = {
                        code: coupon.code,
                        type: coupon.type,
                        discount_amount: parseFloat(coupon.discount_amount) || 0,
                        discount_formatted: discountFormatted,
                        new_total: coupon.new_total || 0,
                        new_total_formatted: coupon.new_total_formatted || ''
                    };
                    
                    // Hide the form and show applied coupon
                    $('#yatra-coupon-form').hide();
                    $('#yatra-coupon-toggle-btn').hide();
                    
                    // Show applied coupon display
                    const $applied = $('#yatra-applied-coupon');
                    $applied.find('.yatra-coupon-code-display').text(coupon.code);
                    $applied.find('.yatra-coupon-discount').text('-' + appliedCoupon.discount_formatted);
                    $applied.show();
                    
                    // Update price display
                    updatePriceWithDiscount(appliedCoupon);
                }
            })
            .catch(error => {
                console.error('Error loading coupon from session:', error);
            });
        }
        
        /**
         * Check URL for coupon parameter and auto-apply
         */
        function checkUrlForCoupon() {
            const urlParams = new URLSearchParams(window.location.search);
            const couponCode = urlParams.get('coupon');
            
            if (couponCode && couponCode.trim()) {
                // Set the coupon code in the input
                $('#yatra-coupon-code').val(couponCode.trim().toUpperCase());
                
                // Auto-apply the coupon
                applyCoupon();
                
                // Remove coupon parameter from URL without page reload
                urlParams.delete('coupon');
                const newUrl = window.location.pathname + (urlParams.toString() ? '?' + urlParams.toString() : '');
                window.history.replaceState({}, '', newUrl);
            }
        }
        
        // Check URL for coupon parameter first (takes priority)
        // If URL has coupon, it will be applied and session updated
        // If no URL coupon, load existing coupon from session
        const urlParams = new URLSearchParams(window.location.search);
        const urlCoupon = urlParams.get('coupon');
        
        if (urlCoupon && urlCoupon.trim()) {
            // URL coupon takes priority - apply it
            checkUrlForCoupon();
        } else {
            // No URL coupon - load from session
            loadCouponFromSession();
        }
        
        // Trigger gateway change to show initial info
        $('input[name="payment_gateway"]:checked').trigger('change');
        
        // =====================
        // Additional Services Selection
        // =====================
        
        // Handle additional service checkbox changes
        $(document).on('change', '#yatra-additional-services input[type="checkbox"]', function() {
            const $checkbox = $(this);
            const $serviceItem = $checkbox.closest('.yatra-service-item');
            const serviceId = $serviceItem.data('service-id');
            const servicePrice = parseFloat($serviceItem.data('service-price')) || 0;
            const servicePricePer = $serviceItem.data('service-price-per') || 'booking';
            const isRequired = $serviceItem.data('is-required') === 1 || $serviceItem.data('is-required') === '1';
            const isChecked = $checkbox.is(':checked');
            
            // Prevent unchecking required services
            if (isRequired && !isChecked) {
                $checkbox.prop('checked', true);
                return;
            }
            
            // Update visual state
            if (isChecked) {
                $serviceItem.addClass('yatra-service-selected');
            } else {
                $serviceItem.removeClass('yatra-service-selected');
            }
            
            // Update booking session with selected services
            updateServicesInSession();
        });
        
        // Accommodation option / travel insurance answer (3.3): keep the
        // session in step (so a reload keeps the choice) and re-price.
        $(document).on('change', 'input[name="accommodation"], input[name="travel_insurance"]', function() {
            const { base: restBase, isPlain } = getRestBase();
            const siteBase = (window.yatraBookingData?.siteUrl || window.location.origin || '').replace(/\/$/, '');
            let sessionUrl;
            if (isPlain) {
                sessionUrl = `${siteBase}/?rest_route=/yatra/v1/booking/session`;
            } else if (restBase.includes('/yatra/v1')) {
                sessionUrl = `${restBase}/booking/session`;
            } else {
                sessionUrl = `${restBase}/yatra/v1/booking/session`;
            }
            const payload = {};
            payload[this.name] = this.value;
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) payload.booking_token = tok;
            } catch (e) { /* ignore */ }
            schedulePricingSummaryRefresh();
            fetch(sessionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                body: JSON.stringify(payload)
            }).catch(function() { /* the summary refresh already carries the choice */ });
        });

        /**
         * Get selected additional services
         */
        function getSelectedServices() {
            const services = [];
            $('#yatra-additional-services input[type="checkbox"]:checked').each(function() {
                const $serviceItem = $(this).closest('.yatra-service-item');
                services.push({
                    id: parseInt($serviceItem.data('service-id')),
                    price: parseFloat($serviceItem.data('service-price')) || 0,
                    price_per: $serviceItem.data('service-price-per') || 'booking'
                });
            });
            return services;
        }
        
        /**
         * Update services in booking session
         */
        function updateServicesInSession() {
            const selectedServices = getSelectedServices();
            const serviceIds = selectedServices.map(s => s.id);
            
            const { base: restBase, isPlain } = getRestBase();
            let sessionUrl;
            if (isPlain && !restBase.includes('/yatra/v1')) {
                sessionUrl = `${restBase}/?rest_route=/yatra/v1/booking/session`;
            } else if (restBase.includes('/yatra/v1')) {
                sessionUrl = `${restBase}/booking/session`;
            } else {
                sessionUrl = `${restBase}/yatra/v1/booking/session`;
            }

            // Carry booking_token from URL so the REST endpoint can rehydrate
            // the session even when PHPSESSID hasn't propagated to the REST
            // context (root cause of the "POST /booking/session 400" we saw
            // on service-toggle). Matches the same pattern the /booking/create
            // submit uses.
            const sessionPayload = { additional_services: serviceIds };
            try {
                const tok = new URLSearchParams(window.location.search).get('booking_token');
                if (tok) sessionPayload.booking_token = tok;
            } catch (e) { /* URLSearchParams unavailable — skip */ }

            fetch(sessionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                body: JSON.stringify(sessionPayload)
            })
            .then(response => response.json())
            .then(response => {
                if (response.success) {
                    schedulePricingSummaryRefresh();
                }
            })
            .catch(error => {
                console.error('Error updating services in session:', error);
            });
        }
    });

    // Add CSS for spinner animation
    const style = document.createElement('style');
    style.textContent = '@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }';
    document.head.appendChild(style);

    // =====================
    // Auth Forms (Login/Register)
    // =====================
    
    // Tab switching
    $(document).on('click', '.yatra-auth-tab, .yatra-switch-tab', function() {
        const tab = $(this).data('tab');
        
        // Update tabs
        $('.yatra-auth-tab').removeClass('active');
        $(`.yatra-auth-tab[data-tab="${tab}"]`).addClass('active');
        
        // Update content
        $('.yatra-auth-content').hide();
        $(`#yatra-auth-${tab}`).show();
    });

    // Toggle password visibility
    $(document).on('click', '.yatra-toggle-password', function() {
        const $input = $(this).parent().find('input');
        const $eyeOpen = $(this).find('.eye-open');
        const $eyeClosed = $(this).find('.eye-closed');
        
        if ($input.attr('type') === 'password') {
            $input.attr('type', 'text');
            $eyeOpen.hide();
            $eyeClosed.show();
        } else {
            $input.attr('type', 'password');
            $eyeOpen.show();
            $eyeClosed.hide();
        }
    });

    // Password strength indicator
    $(document).on('input', '#yatra-reg-password', function() {
        const password = $(this).val();
        const $strengthMeter = $('#yatra-password-strength');
        let strength = 0;
        
        if (password.length >= 8) strength++;
        if (password.match(/[a-z]/) && password.match(/[A-Z]/)) strength++;
        if (password.match(/[0-9]/)) strength++;
        if (password.match(/[^a-zA-Z0-9]/)) strength++;
        
        $strengthMeter.removeClass('weak fair good strong');
        if (password.length > 0) {
            if (strength <= 1) $strengthMeter.addClass('weak');
            else if (strength === 2) $strengthMeter.addClass('fair');
            else if (strength === 3) $strengthMeter.addClass('good');
            else $strengthMeter.addClass('strong');
        }
    });

    // Login form submission via REST API
    $(document).on('submit', '#yatra-login-form', function(e) {
        e.preventDefault();
        
        const $form = $(this);
        const $btn = $form.find('.yatra-auth-submit');
        const $btnText = $btn.find('.btn-text');
        const $btnLoading = $btn.find('.btn-loading');
        const $messageEl = $('#yatra-login-message');
        
        // Remove any existing resend link
        $('.yatra-resend-verification').remove();
        
        // Show loading
        $btn.prop('disabled', true);
        $btnText.hide();
        $btnLoading.css('display', 'flex');
        $messageEl.hide();
        
        // Prepare data for REST API
        const loginData = {
            username: $('#yatra-login-email').val(),
            password: $('#yatra-login-password').val(),
            remember: $('input[name="rememberme"]').is(':checked')
        };
        
        fetch(apiUrl + '/auth/login', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce
            },
            credentials: 'same-origin',
            body: JSON.stringify(loginData)
        })
        .then(response => response.json())
        .then(response => {
            if (response.success) {
                $messageEl.removeClass('error').addClass('success');
                $messageEl.text(response.message || __('Login successful! Redirecting...', 'yatra'));
                $messageEl.show();
                
                // Reload page to show booking form
                setTimeout(function() {
                    window.location.reload();
                }, 1000);
            } else {
                $messageEl.removeClass('success').addClass('error');
                $messageEl.html(response.message || __('Invalid credentials. Please try again.', 'yatra'));
                $messageEl.show();
                
                // If email needs verification, show resend option
                if (response.needs_verification && response.email) {
                    const didntReceiveText = __("Didn't receive the email?", 'yatra');
                    const resendLinkText = __('Resend verification link', 'yatra');
                    const $resendLink = $('<div class="yatra-resend-verification" style="margin-top: 12px; text-align: center;">' +
                        '<span style="color: #6b7280; font-size: 14px;">' + didntReceiveText + ' </span>' +
                        '<button type="button" class="yatra-resend-btn" data-email="' + response.email + '" style="background: none; border: none; color: #3b82f6; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: underline;">' + resendLinkText + '</button>' +
                        '</div>');
                    $messageEl.after($resendLink);
                }
                
                $btn.prop('disabled', false);
                $btnText.show();
                $btnLoading.hide();
            }
        })
        .catch(function() {
            $messageEl.removeClass('success').addClass('error');
            $messageEl.text(__('An error occurred. Please try again.', 'yatra'));
            $messageEl.show();
            
            $btn.prop('disabled', false);
            $btnText.show();
            $btnLoading.hide();
        });
    });

    // Resend verification email
    $(document).on('click', '.yatra-resend-btn', function(e) {
        e.preventDefault();
        
        const $btn = $(this);
        const email = $btn.data('email');
        const $messageEl = $('#yatra-login-message');
        
        // Don't allow click if countdown is active
        if ($btn.data('countdown-active')) {
            return;
        }
        
        // Disable button and show loading
        $btn.prop('disabled', true).text(__('Sending...', 'yatra'));
        
        fetch(apiUrl + '/auth/resend-verification', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce
            },
            credentials: 'same-origin',
            body: JSON.stringify({ email: email })
        })
        .then(response => response.json())
        .then(response => {
            if (response.success) {
                $messageEl.removeClass('error').addClass('success');
                $messageEl.text(response.message);
                $messageEl.show();
                $('.yatra-resend-verification').remove();
            } else if (response.rate_limited && response.remaining_seconds) {
                // Start countdown timer
                startResendCountdown($btn, response.remaining_seconds);
                $messageEl.removeClass('success').addClass('error');
                $messageEl.text(__('Please wait before requesting another email.', 'yatra'));
                $messageEl.show();
            } else {
                $messageEl.removeClass('success').addClass('error');
                $messageEl.text(response.message);
                $messageEl.show();
                $btn.prop('disabled', false).text(__('Resend verification link', 'yatra'));
            }
        })
        .catch(function() {
            $messageEl.removeClass('success').addClass('error');
            $messageEl.text(__('An error occurred. Please try again.', 'yatra'));
            $messageEl.show();
            $btn.prop('disabled', false).text(__('Resend verification link', 'yatra'));
        });
    });

    // Countdown timer for resend button
    function startResendCountdown($btn, seconds) {
        $btn.data('countdown-active', true);
        $btn.prop('disabled', true);
        
        const updateCountdown = () => {
            if (seconds <= 0) {
                $btn.data('countdown-active', false);
                $btn.prop('disabled', false);
                $btn.html(__('Resend verification link', 'yatra'));
                return;
            }
            
            const mins = Math.floor(seconds / 60);
            const secs = seconds % 60;
            const timeStr = mins > 0 
                ? `${mins}:${secs.toString().padStart(2, '0')}` 
                : `${secs}s`;
            
            // Resend-OTP countdown label. The %s placeholder is the
            // remaining time as MM:SS — we wrap the literal so the
            // whole sentence translates, then slot the timer in via
            // replace() to avoid a dynamic msgid that gettext can't
            // extract.
            /* translators: %s is the remaining time (e.g. "0:45") before the verification code can be resent. */
            const resendTxt = __('Resend in %s', 'yatra').replace('%s', timeStr);
            $btn.html(`<span style="color: #9ca3af;">${resendTxt}</span>`);
            
            seconds--;
            setTimeout(updateCountdown, 1000);
        };
        
        updateCountdown();
    }

    // Registration form submission via REST API
    $(document).on('submit', '#yatra-register-form', function(e) {
        e.preventDefault();
        
        const $form = $(this);
        const $btn = $form.find('.yatra-auth-submit');
        const $btnText = $btn.find('.btn-text');
        const $btnLoading = $btn.find('.btn-loading');
        const $messageEl = $('#yatra-register-message');
        
        // Validate passwords match
        const password = $('#yatra-reg-password').val();
        const confirmPassword = $('#yatra-reg-confirm-password').val();
        
        if (password !== confirmPassword) {
            $messageEl.removeClass('success').addClass('error');
            $messageEl.text(__('Passwords do not match.', 'yatra'));
            $messageEl.show();
            return;
        }
        
        // Show loading
        $btn.prop('disabled', true);
        $btnText.hide();
        $btnLoading.css('display', 'flex');
        $messageEl.hide();
        
        // Prepare data for REST API
        const registerData = {
            first_name: $('#yatra-reg-first-name').val(),
            last_name: $('#yatra-reg-last-name').val(),
            email: $('#yatra-reg-email').val(),
            phone: $('#yatra-reg-phone').val(),
            password: password,
            confirm_password: confirmPassword
        };
        
        // reCAPTCHA v3: this form posts straight to /auth/register, so it must
        // carry its own token when the operator protects registration — the
        // server rejects an empty one outright, whatever the score threshold.
        // Resolves to '' when reCAPTCHA is off or unavailable, so the normal
        // (unprotected) flow is completely unchanged.
        const yatraRcReg = window.yatraRecaptcha;
        const regTokenPromise = (yatraRcReg && typeof yatraRcReg.protects === 'function'
            && yatraRcReg.protects('registration') && typeof yatraRcReg.execute === 'function')
            ? yatraRcReg.execute('registration')
            : Promise.resolve('');

        regTokenPromise.catch(function () { return ''; }).then(function (regToken) {
        if (regToken) {
            registerData.recaptcha_token = regToken;
        }

        fetch(apiUrl + '/auth/register', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce
            },
            credentials: 'same-origin',
            body: JSON.stringify(registerData)
        })
        .then(response => response.json())
        .then(response => {
            if (response.success) {
                $messageEl.removeClass('error').addClass('success');
                $messageEl.text(response.message || __('Account created! Please check your email to verify.', 'yatra'));
                $messageEl.show();
                
                // Reset form
                $form[0].reset();
                $('#yatra-password-strength').removeClass('weak fair good strong');
                
                // If verification is required, switch to login tab after a delay
                if (response.require_verification) {
                    $btn.prop('disabled', false);
                    $btnText.show();
                    $btnLoading.hide();
                    
                    // Show message and switch to login tab after 3 seconds
                    setTimeout(function() {
                        // Switch to login tab
                        $('.yatra-auth-tab').removeClass('active');
                        $('.yatra-auth-tab[data-tab="login"]').addClass('active');
                        $('.yatra-auth-content').hide();
                        $('#yatra-auth-login').show();
                        
                        // Show info message on login tab
                        const $loginMessage = $('#yatra-login-message');
                        $loginMessage.removeClass('error').addClass('success');
                        $loginMessage.text(__('Please check your email and click the verification link, then login here.', 'yatra'));
                        $loginMessage.show();
                    }, 3000);
                } else {
                    // Reload page if no verification required (shouldn't happen normally)
                    setTimeout(function() {
                        window.location.reload();
                    }, 1000);
                }
            } else {
                $messageEl.removeClass('success').addClass('error');
                $messageEl.text(response.message || __('Registration failed. Please try again.', 'yatra'));
                $messageEl.show();
                
                $btn.prop('disabled', false);
                $btnText.show();
                $btnLoading.hide();
            }
        })
        .catch(function() {
            $messageEl.removeClass('success').addClass('error');
            $messageEl.text(__('An error occurred. Please try again.', 'yatra'));
            $messageEl.show();
            
            $btn.prop('disabled', false);
            $btnText.show();
            $btnLoading.hide();
        });
        }); // end reCAPTCHA token wrapper
    });

    // ---------------------------------------------------------------------
    // Date field picker upgrade (fast year navigation for Date of Birth)
    // ---------------------------------------------------------------------
    // A native <input type="date"> popup only steps one month at a time, so
    // reaching a birth year like 1990 takes many clicks. Where flatpickr is
    // available (and on non-touch devices, since mobile native pickers already
    // have good year wheels) we upgrade `.yatra-js-date` inputs to a flatpickr
    // whose header year is directly typeable/scrollable. Fully guarded: with no
    // flatpickr, or on mobile, the native input is left untouched and working.
    var yatraIsMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent || '');

    function yatraUpgradeDateField(input) {
        if (!input || input.dataset.yatraFp === '1') return;
        if (typeof window.flatpickr === 'undefined') return;
        if (yatraIsMobile) return; // native mobile date wheels already navigate years well
        input.dataset.yatraFp = '1';
        var isDob = input.getAttribute('data-yatra-dob') === '1';
        // Turn off the native date UI so flatpickr is the only picker; the
        // submitted value stays ISO (Y-m-d) so FormData/back-end are unchanged.
        try { input.type = 'text'; } catch (e) {}
        window.flatpickr(input, {
            dateFormat: 'Y-m-d',
            allowInput: true,
            maxDate: isDob ? 'today' : null,
            defaultDate: input.value || null
        });
    }

    function yatraUpgradeDateFields(root) {
        var scope = (root && root.querySelectorAll) ? root : document;
        var list = scope.querySelectorAll('input.yatra-js-date');
        for (var i = 0; i < list.length; i++) {
            yatraUpgradeDateField(list[i]);
        }
    }

    function yatraInitDatePickers() {
        yatraUpgradeDateFields(document);
        // The traveler form is injected via AJAX, so watch for inserted inputs.
        if (typeof MutationObserver === 'undefined' || !document.body) return;
        var obs = new MutationObserver(function (mutations) {
            for (var m = 0; m < mutations.length; m++) {
                var added = mutations[m].addedNodes;
                for (var n = 0; n < added.length; n++) {
                    var node = added[n];
                    if (!node || node.nodeType !== 1) continue;
                    if (node.matches && node.matches('input.yatra-js-date')) {
                        yatraUpgradeDateField(node);
                    } else if (node.querySelectorAll) {
                        yatraUpgradeDateFields(node);
                    }
                }
            }
        });
        obs.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', yatraInitDatePickers);
    } else {
        yatraInitDatePickers();
    }

    // End of document ready
})(jQuery);
