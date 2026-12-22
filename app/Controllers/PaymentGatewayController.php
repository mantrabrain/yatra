<?php

declare(strict_types=1);

namespace Yatra\Controllers;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Yatra\PaymentGateways\PaymentGatewayRegistry;
use Yatra\Repositories\BookingRepository;
use Yatra\Repositories\PaymentRepository;
use Yatra\Repositories\TripRepository;
use Yatra\Helpers\FormatHelper;
use Yatra\Services\PdfService;
use Yatra\Services\SettingsService;

/**
 * Payment Gateway REST API Controller
 * 
 * Handles payment gateway operations and payment processing
 */
class PaymentGatewayController extends BaseController
{
    private PaymentGatewayRegistry $registry;
    private BookingRepository $bookingRepository;
    private PaymentRepository $paymentRepository;
    private TripRepository $tripRepository;

    public function __construct()
    {
        $this->registry = PaymentGatewayRegistry::getInstance();
        $this->bookingRepository = new BookingRepository();
        $this->paymentRepository = new PaymentRepository();
        $this->tripRepository = new TripRepository();
    }

    public function register_routes(): void
    {
        $namespace = 'yatra/v1';
        $base = 'payment';

        // Get gateway definitions for admin settings
        register_rest_route($namespace, '/' . $base . '/gateways/definitions', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'get_gateway_definitions'],
                'permission_callback' => [$this, 'check_admin_permission'],
            ],
        ]);

        // Get available gateways for checkout
        register_rest_route($namespace, '/' . $base . '/gateways', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'get_available_gateways'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // Save gateway config
        register_rest_route($namespace, '/' . $base . '/gateways/(?P<gateway_id>[a-z_]+)/config', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'save_gateway_config'],
                'permission_callback' => [$this, 'check_admin_permission'],
            ],
        ]);

        // Create payment intent
        register_rest_route($namespace, '/' . $base . '/create-intent', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create_payment_intent'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // Confirm payment
        register_rest_route($namespace, '/' . $base . '/confirm', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'confirm_payment'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // Webhook handlers
        register_rest_route($namespace, '/' . $base . '/webhook/(?P<gateway>[a-z_]+)', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'handle_webhook'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // Payment callback (for redirect-based payments)
        register_rest_route($namespace, '/' . $base . '/callback/(?P<gateway>[a-z_]+)', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'handle_callback'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // Get payment status
        register_rest_route($namespace, '/' . $base . '/status/(?P<booking_id>[\d]+)', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'get_payment_status'],
                'permission_callback' => '__return_true',
            ],
        ]);

        register_rest_route($namespace, '/' . $base . '/remaining', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create_remaining_balance_intent'],
                'permission_callback' => [$this, 'check_customer_permission'],
            ],
        ]);

        register_rest_route($namespace, '/' . $base . '/remaining/session', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'start_remaining_payment_session'],
                'permission_callback' => [$this, 'check_customer_permission'],
            ],
        ]);

        // Download invoice for a payment
        register_rest_route($namespace, '/' . $base . '/(?P<payment_id>[\d]+)/invoice', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'download_invoice'],
                'permission_callback' => '__return_true', // Auth checked inside callback
            ],
        ]);

        // Download travel voucher for a payment
        register_rest_route($namespace, '/' . $base . '/(?P<payment_id>[\d]+)/voucher', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'download_voucher'],
                'permission_callback' => '__return_true', // Auth checked inside callback
            ],
        ]);

        // Download a pro-forma invoice for a booking that has no payment yet
        // (offline gateways, e.g. Bank Transfer). Includes payment instructions
        // so the customer knows how to pay. Auth checked inside the callback.
        register_rest_route($namespace, '/booking/(?P<booking_id>[\d]+)/invoice', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'download_booking_invoice'],
                'permission_callback' => '__return_true',
            ],
        ]);
    }

    /**
     * Payment gateway config — critical-sensitivity cap. By default
     * only the Owner role holds `yatra_manage_payment_gateways`
     * (Manager doesn't, deliberately — gateway keys are among the
     * most sensitive credentials on the site). WP admins pass via
     * the Team module's admin-fallback filter.
     */
    public function check_admin_permission(): bool
    {
        return current_user_can('yatra_manage_payment_gateways');
    }

    public function check_customer_permission(): bool
    {
        return is_user_logged_in();
    }

    /**
     * Get gateway definitions for admin settings
     */
    public function get_gateway_definitions(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response([
            'gateways' => $this->registry->getDefinitions(),
            'currency' => get_option('yatra_currency', 'USD'),
        ], 200);
    }

    public function create_remaining_balance_intent(WP_REST_Request $request)
    {
        $bookingId = (int) $request->get_param('booking_id');
        $method = sanitize_text_field($request->get_param('method') ?: 'stripe');

        if ($bookingId <= 0) {
            return new WP_Error('invalid_booking', __('Invalid booking ID provided.', 'yatra'), ['status' => 400]);
        }

        $booking = $this->bookingRepository->find($bookingId);

        if (!$booking) {
            return new WP_Error('booking_not_found', __('Booking not found.', 'yatra'), ['status' => 404]);
        }

        $currentUser = get_current_user_id();
        if (!$currentUser || (int) $booking->user_id !== $currentUser) {
            return new WP_Error('forbidden', __('You do not have permission to pay for this booking.', 'yatra'), ['status' => 403]);
        }

        $remainingAmount = (float) ($booking->amount_due ?? ($booking->total_amount - $booking->amount_paid));

        if ($remainingAmount <= 0) {
            return new WP_Error('no_balance_due', __('This booking is already fully paid.', 'yatra'), ['status' => 400]);
        }

        $customerEmail = $booking->contact_email ?? ($booking->customer_email ?? '');
        $customerName = trim(($booking->contact_first_name ?? '') . ' ' . ($booking->contact_last_name ?? ''));

        // Append `balance=paid` to the gateway's return URL so the booking-confirmation
        // template can render a "balance just paid" banner instead of the generic "booking
        // confirmed" copy. Same canonical URL — the flag only switches contextual content.
        $confirmationUrl = $this->getConfirmationUrl($booking->reference ?? (string) $bookingId);
        $confirmationUrl = add_query_arg('balance', 'paid', $confirmationUrl);

        // Customer-account base is configurable under Settings → Permalink. Don't
        // hardcode `/my-account` — that breaks for sites that have customised the slug.
        $accountUrl = home_url('/' . SettingsService::getAccountBase());
        $cancelUrl = add_query_arg(
            ['tab' => 'payments', 'payment' => 'cancelled'],
            $accountUrl
        );

        $paymentData = [
            'amount' => $remainingAmount,
            'currency' => $booking->currency ?? get_option('yatra_currency', 'USD'),
            'booking_id' => $bookingId,
            'customer_email' => $customerEmail,
            'customer_name' => $customerName ?: $customerEmail,
            'return_url' => $confirmationUrl,
            'description' => sprintf(
                /* translators: %s: booking reference. */
                __('Remaining balance for Booking #%s', 'yatra'),
                $booking->reference ?? $bookingId
            ),
            'cancel_url' => $cancelUrl,
        ];

        $result = $this->registry->processPayment($method, $paymentData);

        if (!$result['success']) {
            $message = $result['error'] ?? $result['message'] ?? __('Unable to initiate payment.', 'yatra');
            return new WP_Error('payment_error', $message, ['status' => 400]);
        }

        return new WP_REST_Response([ 'success' => true, 'data' => $result ], 200);
    }

    public function start_remaining_payment_session(WP_REST_Request $request)
    {
        if (!function_exists('yatra_start_session')) {
            return new WP_Error('session_unavailable', __('Booking session helpers not loaded.', 'yatra'), ['status' => 500]);
        }

        yatra_start_session();

        $bookingId = (int) $request->get_param('booking_id');

        if ($bookingId <= 0) {
            return new WP_Error('invalid_booking', __('Invalid booking ID provided.', 'yatra'), ['status' => 400]);
        }

        $booking = $this->bookingRepository->findWithTrip($bookingId);

        if (!$booking) {
            return new WP_Error('booking_not_found', __('Booking not found.', 'yatra'), ['status' => 404]);
        }

        $currentUser = get_current_user_id();

        if (!$currentUser || (int) $booking->user_id !== $currentUser) {
            return new WP_Error('forbidden', __('You do not have permission to pay for this booking.', 'yatra'), ['status' => 403]);
        }

        $remainingAmount = (float) ($booking->amount_due ?? ($booking->total_amount - $booking->amount_paid));

        if ($remainingAmount <= 0) {
            return new WP_Error('no_balance_due', __('This booking is already fully paid.', 'yatra'), ['status' => 400]);
        }

        $trip = $this->tripRepository->findPublished((int) $booking->trip_id);

        if (!$trip) {
            return new WP_Error('trip_not_found', __('Trip associated with this booking is unavailable.', 'yatra'), ['status' => 400]);
        }

        $currency = $booking->currency ?? SettingsService::getCurrency();
        $travelersCount = (int) ($booking->travelers_count ?? $booking->travelers ?? 1);
        $travelersCount = max(1, $travelersCount);
        $pricePerPerson = $travelersCount > 0 ? ((float) $booking->total_amount / $travelersCount) : (float) $trip->sale_price;

        // Use dedicated remaining session (separate from booking session)
        $remainingSessionData = [
            'booking_id' => (int) $booking->id,
            'booking_reference' => $booking->reference ?? '',
            'trip_id' => (int) $trip->id,
            'trip_title' => $trip->title,
            'trip_slug' => $trip->slug,
            'trip_price' => $pricePerPerson,
            'trip_featured_image' => $trip->featured_image ?? '',
            'currency' => $currency,
            'travel_date' => $booking->travel_date,
            'travelers' => $travelersCount,
            'remaining_amount' => $remainingAmount,
            'amount_paid' => (float) ($booking->amount_paid ?? 0),
            'total_amount' => (float) ($booking->total_amount ?? 0),
            'contact_first_name' => $booking->contact_first_name ?? '',
            'contact_last_name' => $booking->contact_last_name ?? '',
            'contact_email' => $booking->contact_email ?? $booking->customer_email ?? '',
            'contact_phone' => $booking->contact_phone ?? $booking->customer_phone ?? '',
        ];

        // Clear any existing booking session to avoid confusion
        yatra_clear_booking_session();
        // Set the remaining payment session
        yatra_set_remaining_session($remainingSessionData);

        $checkoutUrl = yatra_get_checkout_url();
        // Custom booking page is a normal WP page: pass trip slug so embedded booking UI can resolve the trip.
        if (!empty($trip->slug) && SettingsService::useCustomBookingPage()) {
            $checkoutUrl = add_query_arg('trip', rawurlencode((string) $trip->slug), $checkoutUrl);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => [
                'checkout_url' => $checkoutUrl,
                'booking_reference' => $booking->reference ?? '',
                'return_url' => $this->getConfirmationUrl($booking->reference ?? ''),
            ],
        ]);
    }

    /**
     * Get available gateways for checkout.
     *
     * For the *remaining-balance* checkout (when `yatra_has_remaining_session()` is
     * true OR the request explicitly carries `?context=remaining`), offline gateways
     * are filtered out — Pay Later / Bank Transfer don't actually collect money, so
     * picking them to "settle a balance" leaves the booking still unpaid and the
     * customer thinking they finished the flow. Filterable via
     * `yatra_remaining_payment_allowed_gateways` if a site needs custom behaviour.
     */
    public function get_available_gateways(WP_REST_Request $request): WP_REST_Response
    {
        $gateways = $this->registry->getForCheckout();

        $context = sanitize_key((string) ($request->get_param('context') ?? ''));
        $isRemainingFlow = $context === 'remaining'
            || (function_exists('yatra_has_remaining_session') && yatra_has_remaining_session());

        if ($isRemainingFlow) {
            $gateways = array_values(array_filter($gateways, static function ($gw) {
                return empty($gw['is_offline']);
            }));

            /**
             * Filter the gateway list shown in the remaining-balance checkout.
             *
             * Default: every offline gateway (Pay Later, Bank Transfer, etc.) is
             * removed so the customer can only pick a real-money method.
             *
             * @param array $gateways Gateway entries (id, title, is_offline, …).
             */
            $gateways = apply_filters('yatra_remaining_payment_allowed_gateways', $gateways);
        }

        return new WP_REST_Response([
            'gateways' => $gateways,
            'currency' => get_option('yatra_currency', 'USD'),
            'context' => $isRemainingFlow ? 'remaining' : 'initial',
        ], 200);
    }

    /**
     * Save gateway configuration
     */
    public function save_gateway_config(WP_REST_Request $request)
    {
        $gatewayId = $request->get_param('gateway_id');
        $config = $request->get_json_params();

        $gateway = $this->registry->get($gatewayId);
        if (!$gateway) {
            return new WP_Error('invalid_gateway', __('Gateway not found', 'yatra'), ['status' => 404]);
        }

        $saved = $gateway->saveConfig($config);

        if ($saved) {
            /**
             * Fires after a payment gateway configuration is saved (telemetry / integrations).
             *
             * @param string               $gatewayId Gateway id.
             * @param array<string, mixed> $config    Sanitized-bound request body.
             */
            do_action('yatra_payment_gateway_config_saved', (string) $gatewayId, is_array($config) ? $config : []);
        }

        return new WP_REST_Response([
            'success' => $saved,
            'message' => $saved ? __('Gateway configuration saved', 'yatra') : __('Failed to save configuration', 'yatra'),
        ], $saved ? 200 : 500);
    }

    /**
     * Create payment intent
     */
    public function create_payment_intent(WP_REST_Request $request)
    {
        $gatewayId = sanitize_text_field($request->get_param('gateway'));
        $paymentData = [
            'amount' => (float) $request->get_param('amount'),
            'currency' => sanitize_text_field($request->get_param('currency') ?: get_option('yatra_currency', 'USD')),
            'booking_id' => (int) $request->get_param('booking_id'),
            'trip_id' => (int) $request->get_param('trip_id'),
            'trip_date' => sanitize_text_field($request->get_param('trip_date') ?? ''),
            'customer_email' => sanitize_email($request->get_param('customer_email')),
            'customer_name' => sanitize_text_field($request->get_param('customer_name')),
            'return_url' => esc_url_raw($request->get_param('return_url')),
        ];

        // Enrich payment data with booking context (reference, trip title, cancel URL).
        // SECURITY: when a booking_id is supplied, the authoritative amount/currency must come
        // from the database row, NOT from the client. Otherwise an attacker can pay $1 for a
        // $1000 trip by tampering with the JSON body.
        if ($paymentData['booking_id'] > 0) {
            $booking = $this->bookingRepository->find($paymentData['booking_id']);
            if (!$booking) {
                return new WP_Error('booking_not_found', __('Booking not found.', 'yatra'), ['status' => 404]);
            }

            // If the booking is owned by a registered user, only that user (or an admin) may pay it.
            // Guest bookings (user_id = 0) remain payable without auth — the booking session controls access.
            $bookingUserId = (int) ($booking->user_id ?? 0);
            if ($bookingUserId > 0) {
                $currentUserId = (int) get_current_user_id();
                if ($currentUserId !== $bookingUserId && !current_user_can('manage_options')) {
                    return new WP_Error('forbidden', __('You do not have permission to pay for this booking.', 'yatra'), ['status' => 403]);
                }
            }

            // Reject already-paid bookings to prevent duplicate intents.
            if (isset($booking->payment_status) && $booking->payment_status === 'paid') {
                return new WP_Error('already_paid', __('This booking is already fully paid.', 'yatra'), ['status' => 400]);
            }

            // Server-authoritative amount/currency. Use amount_due, falling back to total - paid for older rows.
            $serverAmount = (float) ($booking->amount_due ?? ($booking->total_amount - $booking->amount_paid));
            $serverCurrency = (string) ($booking->currency ?? get_option('yatra_currency', 'USD'));

            if ($serverAmount <= 0) {
                return new WP_Error('no_balance_due', __('This booking has no outstanding balance.', 'yatra'), ['status' => 400]);
            }

            // Tolerate sub-cent rounding drift only.
            if (abs($paymentData['amount'] - $serverAmount) > 0.01) {
                $this->log_amount_mismatch((int) $booking->id, $paymentData['amount'], $serverAmount);
            }

            // Always overwrite with server values regardless of what the client sent.
            $paymentData['amount'] = $serverAmount;
            $paymentData['currency'] = $serverCurrency;
            $paymentData['reference'] = $booking->reference ?? '';
            $paymentData['trip_title'] = $booking->trip_title ?? '';
            if (empty($paymentData['trip_id'])) {
                $paymentData['trip_id'] = (int) ($booking->trip_id ?? 0);
            }
        }

        if (empty($paymentData['return_url'])) {
            $reference = $paymentData['reference'] ?? (string) $paymentData['booking_id'];
            $paymentData['return_url'] = add_query_arg('payment', 'success', $this->getConfirmationUrl($reference));
        }

        $cancelParam = esc_url_raw($request->get_param('cancel_url'));
        // Fall back to the booking-confirmation page (always a resolvable route) rather
        // than `home_url('/book/?...')`, which 404s under a custom booking base/page.
        $cancelReference = (string) ($paymentData['reference'] ?? $paymentData['booking_id']);
        $paymentData['cancel_url'] = $cancelParam ?: add_query_arg('payment', 'cancelled', $this->getConfirmationUrl($cancelReference));

        if ($paymentData['amount'] <= 0) {
            return new WP_Error('invalid_amount', __('Invalid payment amount', 'yatra'), ['status' => 400]);
        }

        $result = $this->registry->processPayment($gatewayId, $paymentData);

        if (!$result['success']) {
            $errorMessage = $result['error'] ?? $result['message'] ?? __('Payment failed', 'yatra');
            return new WP_Error('payment_error', $errorMessage, ['status' => 400]);
        }

        return new WP_REST_Response($result, 200);
    }

    private function getConfirmationUrl(string $reference): string
    {
        return yatra_get_booking_confirmation_url($reference);
    }

    /**
     * Record an attempted payment-amount mismatch (client sent X, server expects Y).
     * The transaction itself is forced to the server amount; this exists for fraud monitoring.
     */
    private function log_amount_mismatch(int $bookingId, float $clientAmount, float $serverAmount): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log(sprintf(
                '[Yatra] Payment amount mismatch for booking %d: client=%.4f server=%.4f',
                $bookingId,
                $clientAmount,
                $serverAmount
            ));
        }

        /**
         * Fires when a client-supplied payment amount disagrees with the server-side booking amount.
         * Useful for fraud-monitoring integrations.
         */
        do_action('yatra_payment_amount_mismatch', $bookingId, $clientAmount, $serverAmount);
    }

    /**
     * Confirm payment
     */
    public function confirm_payment(WP_REST_Request $request)
    {
        $gatewayId = sanitize_text_field($request->get_param('gateway'));
        $transactionId = sanitize_text_field($request->get_param('transaction_id'));
        $bookingId = (int) $request->get_param('booking_id');
        $saveCard = !empty($request->get_param('save_card'));

        $gateway = $this->registry->get($gatewayId);
        if (!$gateway) {
            return new WP_Error('invalid_gateway', __('Gateway not found', 'yatra'), ['status' => 404]);
        }

        // Offline gateways (Bank Transfer, Pay Later) settle out of band and take
        // no money at checkout. They must NEVER be auto-completed through this
        // endpoint — doing so marks the booking paid + records a "completed"
        // payment before any funds have arrived. Confirmation is a manual admin
        // action once the operator sees the money. Guard here as well as in the
        // gateways' verifyPayment() so a future offline gateway can't regress.
        if ($gateway->isOffline()) {
            return new WP_Error(
                'offline_gateway_manual',
                __('This payment method is settled manually and cannot be confirmed automatically.', 'yatra'),
                ['status' => 400]
            );
        }

        if ($bookingId <= 0 || $transactionId === '') {
            return new WP_Error('invalid_request', __('booking_id and transaction_id are required.', 'yatra'), ['status' => 400]);
        }

        // Resolve the booking up front so we can enforce ownership BEFORE confirming a charge against it.
        // Without this check, an anonymous attacker could mark booking B as paid by replaying a successful
        // transaction_id that actually belongs to booking A.
        $booking = $this->bookingRepository->find($bookingId);
        if (!$booking) {
            return new WP_Error('booking_not_found', __('Booking not found.', 'yatra'), ['status' => 404]);
        }

        $bookingUserId = (int) ($booking->user_id ?? 0);
        // Paying from a payment link (the link was checked when the balance
        // checkout started): the payer needn't be logged in as the owner.
        $viaPaymentLink = function_exists('yatra_get_remaining_session')
            && (int) yatra_get_remaining_session('booking_id', 0) === (int) $booking->id
            && (string) yatra_get_remaining_session('payment_link_id', '') !== '';
        if ($bookingUserId > 0 && !$viaPaymentLink) {
            $currentUserId = (int) get_current_user_id();
            if ($currentUserId !== $bookingUserId && !current_user_can('manage_options')) {
                return new WP_Error('forbidden', __('You do not have permission to confirm this payment.', 'yatra'), ['status' => 403]);
            }
        }

        // Idempotency: if we have already recorded this transaction, return the cached verification result
        // without re-applying the payment. Prevents duplicate ledger rows and double-confirmed bookings
        // when the user reloads the confirmation page.
        $existing = $this->paymentRepository->findByTransactionId($transactionId);
        if ($existing && (int) ($existing->booking_id ?? 0) === $bookingId) {
            return new WP_REST_Response([
                'success' => true,
                'status' => $existing->status ?? 'completed',
                'amount' => (float) ($existing->amount ?? 0),
                'currency' => $existing->currency ?? null,
                'transaction_id' => $transactionId,
                'idempotent' => true,
            ], 200);
        }

        // If a payment with this transaction id is already attached to a DIFFERENT booking, refuse —
        // someone is trying to reuse a stranger's transaction to pay their own booking.
        if ($existing && (int) ($existing->booking_id ?? 0) !== $bookingId) {
            return new WP_Error('transaction_mismatch', __('Transaction does not belong to this booking.', 'yatra'), ['status' => 409]);
        }

        // A gateway that can check the booking before taking the money (PayPal
        // captures an approved order while verifying) is asked to.
        $result = method_exists($gateway, 'verifyPaymentForBooking')
            ? $gateway->verifyPaymentForBooking($transactionId, $bookingId)
            : $gateway->verifyPayment($transactionId);

        // A verified transaction must also be a completed payment, THIS
        // booking's, in its currency.
        if (!empty($result['success'])) {
            $refusal = $this->paymentRefusal($result, $booking, $gatewayId, $transactionId);
            if ($refusal === 'not_paid') {
                return new WP_Error('payment_not_completed', __('The payment provider has not reported this payment as completed.', 'yatra'), ['status' => 409]);
            }
            if ($refusal !== null) {
                return new WP_Error('transaction_mismatch', __('Transaction does not belong to this booking.', 'yatra'), ['status' => 409]);
            }
        }

        if ($result['success']) {
            // Get customer and payment method from result
            $customerId = $result['customer_id'] ?? null;
            $paymentMethodId = $result['payment_method_id'] ?? $result['token_id'] ?? $result['vault_id'] ?? null;

            $passForSchedule = (bool) apply_filters(
                'yatra_pass_gateway_ids_for_scheduled_payments',
                $saveCard,
                $result,
                $bookingId
            );

            $this->handle_successful_payment(
                $bookingId,
                $gatewayId,
                self::canonicalTransactionId($result, $transactionId),
                isset($result['amount']) ? (float) $result['amount'] : null,
                isset($result['currency']) ? (string) $result['currency'] : null,
                ($saveCard || $passForSchedule) ? $customerId : null,
                ($saveCard || $passForSchedule) ? $paymentMethodId : null,
                self::transactionIds($result, $transactionId)
            );
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * Handle webhook
     */
    public function handle_webhook(WP_REST_Request $request)
    {
        $gatewayId = $request->get_param('gateway');
        $gateway = $this->registry->get($gatewayId);

        if (!$gateway) {
            return new WP_Error('invalid_gateway', __('Gateway not found', 'yatra'), ['status' => 404]);
        }

        $data = $request->get_json_params() ?: [];
        $data['raw_body'] = $request->get_body();
        $data['headers'] = $request->get_headers();
        $data['post_data'] = $request->get_body_params(); // For form-encoded data (like PayPal IPN)

        $result = $gateway->handleWebhook($data);

        return new WP_REST_Response($result, 200);
    }

    /**
     * Handle callback (for redirect-based payments)
     */
    public function handle_callback(WP_REST_Request $request): void
    {
        $gatewayId = $request->get_param('gateway');
        $bookingId = (int) $request->get_param('booking_id');
        $status = $request->get_param('status');

        $gateway = $this->registry->get($gatewayId);

        if (!$gateway) {
            wp_redirect(home_url('/booking-failed/'));
            exit;
        }

        // Offline gateways never redirect here, and must never be auto-completed:
        // they settle out of band and are confirmed manually by the operator.
        // Bounce a spoofed `?status=success` callback to the confirmation page
        // (still pending) rather than recording a payment that never happened.
        if ($gateway->isOffline()) {
            wp_redirect(yatra_get_booking_confirmation_url($bookingId > 0 ? (string) $bookingId : ''));
            exit;
        }

        // Get transaction ID from request (varies by gateway)
        $transactionId = $request->get_param('refId')
            ?? $request->get_param('pidx') 
            ?? $request->get_param('transaction_id') 
            ?? '';

        $booking = $bookingId > 0 ? $this->bookingRepository->find($bookingId) : null;

        if ($booking && $status === 'success' && !empty($transactionId)) {
            $result = method_exists($gateway, 'verifyPaymentForBooking')
                ? $gateway->verifyPaymentForBooking((string) $transactionId, $bookingId)
                : $gateway->verifyPayment((string) $transactionId);

            // booking_id is a URL parameter: the transaction must be this
            // booking's, and only what was actually paid is credited.
            if (!empty($result['success']) && $this->paymentRefusal($result, $booking, (string) $gatewayId, (string) $transactionId) === null) {
                $this->handle_successful_payment(
                    $bookingId,
                    $gatewayId,
                    self::canonicalTransactionId($result, (string) $transactionId),
                    isset($result['amount']) ? (float) $result['amount'] : null,
                    isset($result['currency']) ? (string) $result['currency'] : null,
                    null,
                    null,
                    self::transactionIds($result, (string) $transactionId)
                );
                wp_redirect(home_url('/booking-success/?booking_id=' . $bookingId));
                exit;
            }
        }

        wp_redirect(home_url('/booking-failed/'));
        exit;
    }

    /**
     * Does a verified gateway transaction belong to this booking?
     *
     * The public confirm/callback endpoints take the booking id from the
     * request, so a genuine payment made for one booking could otherwise be
     * replayed to settle another. A gateway that reports which booking the
     * transaction was created for (`booking_id`) must name this one, and a
     * reported currency must be the booking's.
     *
     * @return string|null null when the payment may be applied; 'not_paid' when
     *                     the gateway reports no completed, paid amount;
     *                     'mismatch' when it is another booking's or currency's.
     */
    private function paymentRefusal(array $result, object $booking, string $gatewayId, string $transactionId): ?string
    {
        $bookingId = (int) ($booking->id ?? 0);

        // `success` alone isn't enough: some gateways set it when the lookup
        // worked, whatever the payment's state. A reported status must be a
        // paid one.
        $status = strtolower(trim((string) ($result['status'] ?? '')));
        if ($status !== '' && !in_array($status, ['completed', 'succeeded', 'captured', 'confirmed', 'paid', 'success', 'settled'], true)) {
            $this->log_payment_rejected($bookingId, $gatewayId, $transactionId, 'payment status is ' . $status);
            return 'not_paid';
        }

        // Only what the gateway says was paid can be credited.
        if (!isset($result['amount']) || !is_numeric($result['amount']) || (float) $result['amount'] <= 0) {
            $this->log_payment_rejected($bookingId, $gatewayId, $transactionId, 'gateway reported no paid amount');
            return 'not_paid';
        }

        if (isset($result['booking_id']) && (int) $result['booking_id'] !== $bookingId) {
            $this->log_payment_rejected($bookingId, $gatewayId, $transactionId, 'booking mismatch (transaction is for booking ' . (int) $result['booking_id'] . ')');
            return 'mismatch';
        }

        $paidCurrency = strtoupper(trim((string) ($result['currency'] ?? '')));
        $bookingCurrency = strtoupper(trim((string) ($booking->currency ?? '')));
        if ($paidCurrency !== '' && $bookingCurrency !== '' && $paidCurrency !== $bookingCurrency) {
            $this->log_payment_rejected($bookingId, $gatewayId, $transactionId, 'currency ' . $paidCurrency . ' does not match booking currency ' . $bookingCurrency);
            return 'mismatch';
        }

        return null;
    }

    /**
     * The id a payment is recorded under, so every path records the same one
     * and recognises it: the PayPal capture, the Stripe PaymentIntent, the
     * T-Bank order — whichever id the request happened to carry.
     */
    private static function canonicalTransactionId(array $result, string $transactionId): string
    {
        foreach (['capture_id', 'payment_intent_id', 'order_id'] as $key) {
            if (!empty($result[$key]) && is_scalar($result[$key])) {
                return (string) $result[$key];
            }
        }

        return $transactionId;
    }

    /** Every id the gateway reported for this payment. */
    private static function transactionIds(array $result, string $transactionId): array
    {
        $ids = [$transactionId];
        foreach (['capture_id', 'payment_intent_id', 'charge_id', 'order_id', 'payment_id'] as $key) {
            if (!empty($result[$key]) && is_scalar($result[$key])) {
                $ids[] = (string) $result[$key];
            }
        }

        return array_values(array_unique($ids));
    }

    private function log_payment_rejected(int $bookingId, string $gatewayId, string $transactionId, string $reason): void
    {
        \Yatra\Utils\Logger::warning('Payment not applied to booking', [
            'booking_id' => $bookingId,
            'gateway' => $gatewayId,
            'transaction_id' => $transactionId,
            'reason' => $reason,
        ]);

        /**
         * Fires when a verified payment is refused for a booking (wrong booking or currency).
         * Useful for fraud monitoring.
         */
        do_action('yatra_payment_rejected', $bookingId, $gatewayId, $transactionId, $reason);
    }

    /**
     * Credit a payment that a redirect gateway (Mollie, Paystack, …) reports
     * for a booking: when the customer comes back from the gateway, or when
     * the gateway's webhook arrives.
     *
     * Runs exactly the checks of the public confirm endpoint — the gateway is
     * asked for the payment, which must be completed, made for this booking,
     * in its currency, for a real amount, and not recorded before under any
     * of its ids — and records it the same way. Safe to call repeatedly.
     *
     * @param bool $requireBookingMatch Also require the gateway to name this
     *                                   booking as the one the payment was made
     *                                   for (used when the id came from a URL).
     * @return bool True when the payment is (now or already) recorded.
     */
    public function confirmVerifiedGatewayPayment(string $gatewayId, string $transactionId, int $bookingId, bool $requireBookingMatch = false): bool
    {
        $gatewayId = sanitize_key($gatewayId);
        $transactionId = sanitize_text_field($transactionId);
        if ($gatewayId === '' || $transactionId === '' || $bookingId <= 0) {
            return false;
        }

        $gateway = $this->registry->get($gatewayId);
        if (!$gateway || $gateway->isOffline()) {
            return false;
        }

        $booking = $this->bookingRepository->find($bookingId);
        if (!$booking) {
            return false;
        }

        $existing = $this->paymentRepository->findByTransactionId($transactionId);
        if ($existing) {
            return (int) ($existing->booking_id ?? 0) === $bookingId;
        }

        try {
            $result = method_exists($gateway, 'verifyPaymentForBooking')
                ? $gateway->verifyPaymentForBooking($transactionId, $bookingId)
                : $gateway->verifyPayment($transactionId);
        } catch (\Throwable $e) {
            return false;
        }

        if (empty($result['success']) || $this->paymentRefusal($result, $booking, $gatewayId, $transactionId) !== null) {
            return false;
        }

        if ($requireBookingMatch && (int) ($result['booking_id'] ?? 0) !== $bookingId) {
            $this->log_payment_rejected($bookingId, $gatewayId, $transactionId, 'payment does not name this booking');
            return false;
        }

        // Hand on the saved card exactly as the confirm endpoint does when the
        // customer did not tick "save card": only when Scheduled Payments asks
        // for it. Without this, a payment recorded here (the customer's return
        // from Stripe usually beats the webhook) reached Scheduled Payments
        // with no card, so the balance was scheduled as a payment link instead
        // of an automatic charge, and the later webhook was a no-op.
        $customerId = $result['customer_id'] ?? null;
        $paymentMethodId = $result['payment_method_id'] ?? $result['token_id'] ?? $result['vault_id'] ?? null;
        $passForSchedule = (bool) apply_filters(
            'yatra_pass_gateway_ids_for_scheduled_payments',
            false,
            $result,
            $bookingId
        );

        $this->handle_successful_payment(
            $bookingId,
            $gatewayId,
            self::canonicalTransactionId($result, $transactionId),
            isset($result['amount']) ? (float) $result['amount'] : null,
            isset($result['currency']) ? (string) $result['currency'] : null,
            $passForSchedule ? $customerId : null,
            $passForSchedule ? $paymentMethodId : null,
            self::transactionIds($result, $transactionId)
        );

        return true;
    }

    /**
     * Get payment status
     *
     * Endpoint is public (`__return_true` permission) so guest checkouts can poll. Authorisation
     * is enforced inline: registered-user bookings require the owning user (or an admin); guest
     * bookings additionally require a matching short-lived booking_token transient so a stranger
     * can't enumerate booking IDs to harvest payment metadata.
     */
    public function get_payment_status(WP_REST_Request $request)
    {
        $bookingId = (int) $request->get_param('booking_id');
        $bookingToken = sanitize_text_field((string) ($request->get_param('booking_token') ?? ''));

        if ($bookingId <= 0) {
            return new WP_Error('invalid_booking', __('Invalid booking ID.', 'yatra'), ['status' => 400]);
        }

        $payment = $this->paymentRepository->findLatestByBookingId($bookingId);

        if (!$payment) {
            return new WP_Error('payment_not_found', __('Payment not found', 'yatra'), ['status' => 404]);
        }

        $booking = $this->bookingRepository->find($bookingId);
        $bookingUserId = $booking ? (int) ($booking->user_id ?? 0) : 0;
        $currentUserId = (int) get_current_user_id();
        $authorised = false;

        if (current_user_can('manage_options')) {
            $authorised = true;
        } elseif ($bookingUserId > 0 && $currentUserId === $bookingUserId) {
            $authorised = true;
        } elseif ($bookingUserId === 0 && $bookingToken !== '') {
            // Guest booking: require the booking-session transient to prove the requester is the
            // browser that started this checkout.
            $session = get_transient($bookingToken);
            if (is_array($session) && (int) ($session['booking_id'] ?? 0) === $bookingId) {
                $authorised = true;
            }
        }

        if (!$authorised) {
            if ($currentUserId > 0) {
                return new WP_Error('forbidden', __('You do not have permission to view this payment.', 'yatra'), ['status' => 403]);
            }
            return new WP_Error('unauthorized', __('Authentication required.', 'yatra'), ['status' => 401]);
        }

        return new WP_REST_Response([
            'status' => $payment->status,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
            'gateway' => $payment->payment_gateway ?? $payment->gateway ?? '',
            'transaction_id' => $payment->transaction_id,
            'created_at' => $payment->created_at,
        ], 200);
    }

    /**
     * Record a completed charge against an existing booking (initial or remaining balance).
     * Does not create bookings — only PaymentRepository::create + booking amount/status updates.
     */
    private function handle_successful_payment(
        int $bookingId, 
        string $gateway, 
        string $transactionId, 
        ?float $amount = null, 
        ?string $currency = null,
        ?string $customerId = null,
        ?string $paymentMethodId = null,
        array $alsoKnownAs = []
    ): void {
        if ($bookingId <= 0) {
            return;
        }
        // The customer's return and the gateway's notification can arrive at
        // the same moment. Without a lock both pass the "already recorded?"
        // check before either inserts, and the payment is recorded twice.
        // One payment at a time per booking (MySQL named lock, released below).
        global $wpdb;
        $lock = 'yatra_pay_' . $bookingId . '_' . substr(md5((string) DB_NAME . $wpdb->prefix), 0, 8);
        $locked = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 15)', $lock)) === 1;
        try {
            $this->record_successful_payment($bookingId, $gateway, $transactionId, $amount, $currency, $customerId, $paymentMethodId, $alsoKnownAs);
        } finally {
            if ($locked) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /** @see handle_successful_payment() — runs under the booking's payment lock. */
    private function record_successful_payment(
        int $bookingId,
        string $gateway,
        string $transactionId,
        ?float $amount = null,
        ?string $currency = null,
        ?string $customerId = null,
        ?string $paymentMethodId = null,
        array $alsoKnownAs = []
    ): void {

        // Get booking details
        $booking = $this->bookingRepository->find($bookingId);

        if (!$booking) {
            return;
        }

        // Never credit the amount due on trust: only an amount the gateway
        // reported as paid.
        if ($amount === null || $amount <= 0) {
            return;
        }
        $paid_amount = $amount;
        $payment_currency = $currency ?? $booking->currency;

        // A booking already paid in full can still receive a genuine payment
        // (an old checkout tab or link paid after the operator settled it by
        // hand). It is bound to this booking and recorded once below, so it is
        // kept, as before, for the operator to see and refund; only flagged.
        if ((string) ($booking->payment_status ?? '') === 'paid') {
            \Yatra\Utils\Logger::warning('Payment received for a booking already paid in full', [
                'booking_id' => $bookingId,
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
                'amount' => $amount,
            ]);
        }

        // Idempotency guard: skip if this payment is already recorded — under any of its ids
        // (an order and its capture, a PaymentIntent and its charge) and on any booking (for this
        // booking: a duplicate confirm/return/webhook; for another one: a replayed payment).
        foreach (array_unique(array_filter(array_merge([$transactionId], $alsoKnownAs), 'strlen')) as $knownId) {
            if ($this->paymentRepository->findByTransactionId((string) $knownId)) {
                return;
            }
        }

        // One payment for several bookings (Pro multi-trip cart): this
        // booking keeps its own part; the rest is recorded on the others below.
        $shares = \Yatra\Services\PaymentAllocationService::allocate($bookingId, (float) $paid_amount);
        $paid_amount = $shares[$bookingId];

        $payment_data = [
            'booking_id' => $bookingId,
            'gateway' => $gateway,
            'transaction_id' => $transactionId,
            'amount' => $paid_amount,
            'currency' => $payment_currency,
            'status' => 'completed',
            'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
        ];

        // Create or update payment record
        $this->paymentRepository->create($payment_data);

        // Calculate new amounts
        $new_amount_paid = (float) $booking->amount_paid + $paid_amount;
        $new_amount_due = max(0, (float) $booking->total_amount - $new_amount_paid);

        // Determine payment status
        $payment_status = 'paid';
        if ($new_amount_due > 0) {
            $payment_status = 'partial';
        }

        $previousBookingStatus = (string) ($booking->status ?? 'pending');

        // Only auto-confirm when "Auto-Confirm Bookings" is on; otherwise the
        // booking stays pending for the operator to confirm manually, regardless
        // of a successful (full or partial) payment.
        $should_confirm = \yatra_should_confirm_booking_on_payment($new_amount_due <= 0, $bookingId);

        // Update booking
        $booking_update = [
            'amount_paid' => $new_amount_paid,
            'amount_due' => $new_amount_due,
            'payment_status' => $payment_status,
        ];
        if ($should_confirm) {
            $booking_update['status'] = 'confirmed';
        }
        $this->bookingRepository->update($bookingId, $booking_update);

        if ($should_confirm) {
            \yatra_trigger_booking_confirmed($bookingId, $previousBookingStatus, true);
        }

        // Clear remaining payment session if this was a remaining payment
        if (function_exists('yatra_has_remaining_session') && yatra_has_remaining_session()) {
            yatra_clear_remaining_session();
        }

        \Yatra\Services\PaymentAllocationService::creditOthers($shares, $bookingId, $gateway, $transactionId, (string) $payment_currency, array_filter([
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
        ]));

        do_action('yatra_payment_completed', $bookingId, $gateway, $transactionId, [
            'amount' => $paid_amount,
            'remaining' => $new_amount_due,
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
        ]);
    }

    /**
     * Download invoice PDF for a payment
     */
    public function download_invoice(WP_REST_Request $request)
    {
        $paymentId = (int) $request->get_param('payment_id');
        $isPreview = $request->get_param('preview') === '1';
        $isDownload = $request->get_param('download') === '1';
        $bookingToken = sanitize_text_field((string) ($request->get_param('booking_token') ?? ''));
        $invoiceToken = sanitize_text_field((string) ($request->get_param('invoice_token') ?? ''));

        if ($paymentId <= 0) {
            return new WP_Error('invalid_payment', __('Invalid payment ID.', 'yatra'), ['status' => 400]);
        }

        // Get payment with booking details
        $payment = $this->paymentRepository->findWithBooking($paymentId);

        if (!$payment) {
            return new WP_Error('payment_not_found', __('Payment not found.', 'yatra'), ['status' => 404]);
        }

        // Authorisation:
        //  1. Staff can always access (no further checks): a WP administrator,
        //     or a user holding Yatra's yatra_view_bookings capability, which is
        //     the same audience that already sees every booking in the list.
        //  2. Logged-in owner of the booking can access.
        //  3. Anyone with a valid signed `invoice_token` (HMAC) can access — used on the
        //     booking-confirmation page so guest checkouts and post-session views work.
        //  4. Legacy guest path: `booking_token` (active checkout transient) — kept for BC.
        $currentUserId = (int) get_current_user_id();
        $bookingUserId = (int) ($payment->booking_user_id ?? $payment->user_id ?? 0);
        $paymentBookingId = (int) ($payment->booking_id ?? 0);
        $isAdmin = current_user_can('manage_options') || current_user_can('yatra_view_bookings');
        $authorised = false;

        if ($isAdmin) {
            $authorised = true;
        } elseif ($currentUserId && $bookingUserId && $currentUserId === $bookingUserId) {
            $authorised = true;
        } elseif ($invoiceToken !== '' && self::verifyInvoiceToken($invoiceToken, (int) $payment->id, $paymentBookingId)) {
            $authorised = true;
        } elseif ($bookingToken !== '') {
            $guestEnabled = (bool) SettingsService::get('allow_guest_checkout', true);
            if ($guestEnabled) {
                $session = get_transient($bookingToken);
                if (is_array($session)) {
                    $sessionBookingId = (int) ($session['booking_id'] ?? 0);
                    if ($sessionBookingId > 0 && $paymentBookingId > 0 && $sessionBookingId === $paymentBookingId) {
                        $authorised = true;
                    }
                }
            }
        }

        if (!$authorised) {
            if ($currentUserId) {
                return new WP_Error('forbidden', __('You do not have permission to access this invoice.', 'yatra'), ['status' => 403]);
            }
            return new WP_Error('unauthorized', __('You must be logged in to download invoices.', 'yatra'), ['status' => 401]);
        }

        // Get trip details if available
        $trip = null;
        if (!empty($payment->trip_id)) {
            $trip = $this->tripRepository->find((int) $payment->trip_id);
        }

        // Get company settings
        $companyName = SettingsService::get('company_name', get_bloginfo('name'));
        $companyAddress = SettingsService::get('company_address', '');
        $companyEmail = SettingsService::get('company_email', get_option('admin_email'));
        $companyPhone = SettingsService::get('company_phone', '');
        $currency = SettingsService::getCurrency();
        $currencySymbol = FormatHelper::getCurrencySymbol($currency);

        // Format dates
        $paymentDate = !empty($payment->created_at) ? mysql2date(get_option('date_format'), (string) $payment->created_at) : '';
        $travelDate = !empty($payment->travel_date) ? mysql2date(get_option('date_format'), (string) $payment->travel_date) : '';


        $bookingRef = (string) ($payment->booking_reference ?? $payment->booking_number ?? $payment->reference ?? (string) $paymentId);
        $filename = 'Invoice #' . $bookingRef . '.pdf';


        $pdfService = new PdfService();
        if (!$pdfService->isAvailable()) {
            return new WP_Error(
                'pdf_engine_missing',
                __('Invoice PDF generator is not installed. Please run composer install to install dompdf/dompdf.', 'yatra'),
                ['status' => 500]
            );
        }

        // Get tax breakdown for invoice
        $tax_breakdown = [];
        $tax_amount = 0;
        $subtotal = (float) ($payment->booking_total_amount ?? $payment->amount ?? 0);
        
        if (!empty($payment->tax_details)) {
            $taxes = json_decode($payment->tax_details, true) ?: [];
            foreach ($taxes as $tax) {
                $tax_amount += (float) ($tax['amount'] ?? 0);
                $tax_breakdown[] = [
                    'name' => $tax['name'] ?? 'Tax',
                    'rate' => $tax['rate'] ?? 0,
                    // Pre-formatted like every other invoice figure, so the tax
                    // rows honour the configured separators and symbol position.
                    'amount' => yatra_format_price((float) ($tax['amount'] ?? 0), $currency, false)
                ];
            }
            // Adjust subtotal for tax-exclusive pricing
            if (!empty($payment->tax_inclusive) && $payment->tax_inclusive) {
                $subtotal = (float) ($payment->subtotal ?? $subtotal);
            }
        } elseif (!empty($payment->tax_amount) && $payment->tax_amount > 0) {
            // Single tax fallback
            $tax_amount = (float) $payment->tax_amount;
            $tax_breakdown[] = [
                'name' => __('Tax', 'yatra'),
                'rate' => (float) ($payment->tax_rate ?? 0),
                'amount' => yatra_format_price((float) $tax_amount, $currency, false)
            ];
            // Adjust subtotal for tax-exclusive pricing
            if (!empty($payment->tax_inclusive) && $payment->tax_inclusive) {
                $subtotal = (float) ($payment->subtotal ?? $subtotal);
            } else {
                $subtotal = (float) ($payment->subtotal ?? ($subtotal - $tax_amount));
            }
        }

        $templateData = [
            'company_name' => $companyName,
            'company_address' => $companyAddress,
            'company_address_lines' => \Yatra\Helpers\FormatHelper::companyAddressLines(),
            'company_email' => $companyEmail,
            'company_phone' => $companyPhone,
            'customer_name' => trim(($payment->contact_first_name ?? '') . ' ' . ($payment->contact_last_name ?? '')) ?: ($payment->customer_name ?? __('Customer', 'yatra')),
            'customer_email' => $payment->contact_email ?? $payment->customer_email ?? '',
            'customer_address_lines' => FormatHelper::customerAddressLines($payment),
            // The booking_payments table has no `reference` column — the payment
            // reference is a derived value. Mirror PaymentService::formatPayment
            // (`PAY-%06d`, the same string the React account page shows) so the
            // invoice's "Invoice #" is populated and consistent, instead of blank.
            // A real stored reference (if a future join ever provides one) still wins.
            'payment_ref' => (isset($payment->reference) && (string) $payment->reference !== '')
                ? (string) $payment->reference
                : sprintf('PAY-%06d', (int) ($payment->id ?? 0)),
            'payment_date' => $paymentDate,
            'payment_status' => ucfirst($payment->status ?? 'paid'),
            'status_class' => in_array(strtolower((string) ($payment->status ?? '')), ['paid', 'completed', 'success'], true) ? 'paid' : 'pending',
            'trip_title' => $trip->title ?? $payment->trip_title ?? __('Trip Booking', 'yatra'),
            'payment_method' => $this->gatewayLabel(
                $payment->gateway ?? $payment->payment_method ?? null,
                __('Online', 'yatra')
            ),
            // Booking-only fallback chain (never a payment identifier) so the
            // invoice number always resolves to the booking reference.
            'booking_ref' => $payment->booking_reference ?? $payment->booking_number ?? (string) ($payment->booking_id ?? ''),
            'travel_date' => $travelDate,
            'currency_symbol' => $currencySymbol,
            'amount' => yatra_format_price((float) ($payment->amount ?? 0), $currency, false),
            'booking_total' => yatra_format_price((float) ($payment->booking_total_amount ?? $payment->amount ?? 0), $currency, false),
            'amount_paid' => yatra_format_price((float) ($payment->booking_amount_paid ?? $payment->amount ?? 0), $currency, false),
            'amount_due' => yatra_format_price((float) ($payment->booking_amount_due ?? 0), $currency, false),
            'tax_breakdown' => $tax_breakdown,
            'tax_amount' => yatra_format_price((float) $tax_amount, $currency, false),
            'subtotal' => yatra_format_price((float) $subtotal, $currency, false),
        ];

        $pdfBinary = $pdfService->renderTemplateToPdfSafely('pdf/invoice.php', $templateData, [
            'paper' => 'A4',
            'orientation' => 'portrait',
            'default_font' => 'DejaVu Sans',
        ]);

        if ($isPreview) {
            // For preview, return PDF as inline display
            return new WP_REST_Response([
                'success' => true,
                'pdf_data' => base64_encode($pdfBinary),
                'filename' => $filename,
            ]);
        } else {
            // For download, output PDF as download
            $pdfService->outputPdfDownload($pdfBinary, $filename);
            exit;
        }
    }

    /**
     * Customer-facing label for a gateway id on a document.
     *
     * Uses the same title the checkout shows (operator's custom title, else the
     * gateway's translated one). Falls back to the prettified id — the previous
     * behaviour — when the gateway is not registered any more, so an invoice for
     * a payment taken through a since-removed gateway still reads sensibly.
     */
    private function gatewayLabel(?string $gatewayId, string $fallback = 'Online'): string
    {
        return function_exists('yatra_payment_gateway_label')
            ? yatra_payment_gateway_label($gatewayId, $fallback)
            : ($gatewayId ? ucwords(str_replace(['_', '-'], ' ', $gatewayId)) : $fallback);
    }

    /**
     * Download a PRO-FORMA invoice for a booking that has no payment yet
     * (offline gateways such as Bank Transfer). Shows the amount due and any
     * gateway-supplied payment instructions (via yatra_invoice_payment_instructions)
     * so the customer knows how to pay. Renders the same pdf/invoice.php template.
     */
    public function download_booking_invoice(WP_REST_Request $request)
    {
        $bookingId    = (int) $request->get_param('booking_id');
        $isPreview    = $request->get_param('preview') === '1';
        $bookingToken = sanitize_text_field((string) ($request->get_param('booking_token') ?? ''));
        $invoiceToken = sanitize_text_field((string) ($request->get_param('invoice_token') ?? ''));

        if ($bookingId <= 0) {
            return new WP_Error('invalid_booking', __('Invalid booking ID.', 'yatra'), ['status' => 400]);
        }

        $bookingRepository = new \Yatra\Repositories\BookingRepository();
        $booking = $bookingRepository->find($bookingId);
        if (!$booking) {
            return new WP_Error('booking_not_found', __('Booking not found.', 'yatra'), ['status' => 404]);
        }

        // Authorisation mirrors download_invoice: staff -> owner -> signed
        // booking-scoped invoice_token (paymentId 0) -> guest booking_token.
        // Staff means a WP admin OR a user holding Yatra's booking-view
        // capability, so Pro Team roles (which deliberately don't carry
        // manage_options) can use the admin "Download invoice" action.
        $currentUserId = (int) get_current_user_id();
        $bookingUserId = (int) ($booking->user_id ?? 0);
        $authorised = false;
        if (current_user_can('manage_options') || current_user_can('yatra_view_bookings')) {
            $authorised = true;
        } elseif ($currentUserId && $bookingUserId && $currentUserId === $bookingUserId) {
            $authorised = true;
        } elseif ($invoiceToken !== '' && self::verifyInvoiceToken($invoiceToken, 0, $bookingId)) {
            $authorised = true;
        } elseif ($bookingToken !== '' && (bool) SettingsService::get('allow_guest_checkout', true)) {
            $session = get_transient($bookingToken);
            if (is_array($session) && (int) ($session['booking_id'] ?? 0) === $bookingId) {
                $authorised = true;
            }
        }
        if (!$authorised) {
            return $currentUserId
                ? new WP_Error('forbidden', __('You do not have permission to access this invoice.', 'yatra'), ['status' => 403])
                : new WP_Error('unauthorized', __('You must be logged in to download invoices.', 'yatra'), ['status' => 401]);
        }

        $pdfService = new PdfService();
        if (!$pdfService->isAvailable()) {
            return new WP_Error('pdf_engine_missing', __('Invoice PDF generator is not installed. Please run composer install to install dompdf/dompdf.', 'yatra'), ['status' => 500]);
        }

        $trip = !empty($booking->trip_id) ? $this->tripRepository->find((int) $booking->trip_id) : null;

        $currency = SettingsService::getCurrency();
        $currencySymbol = FormatHelper::getCurrencySymbol($currency);
        $bookingRef = (string) ($booking->reference ?? $booking->booking_number ?? (string) $bookingId);
        $filename = 'Invoice #' . $bookingRef . '.pdf';
        $travelDate = !empty($booking->travel_date) ? mysql2date(get_option('date_format'), (string) $booking->travel_date) : '';

        $total = (float) ($booking->total_amount ?? 0);
        $paid  = (float) ($booking->amount_paid ?? 0);
        $due   = (float) ($booking->amount_due ?? max(0.0, $total - $paid));

        // Gateway-supplied payment instructions (Bank Transfer fills this in Pro).
        $paymentInstructions = apply_filters('yatra_invoice_payment_instructions', [], $booking);

        $templateData = [
            'company_name'    => SettingsService::get('company_name', get_bloginfo('name')),
            'company_address' => SettingsService::get('company_address', ''),
            'company_address_lines' => \Yatra\Helpers\FormatHelper::companyAddressLines(),
            'company_email'   => SettingsService::get('company_email', get_option('admin_email')),
            'company_phone'   => SettingsService::get('company_phone', ''),
            'customer_name'   => trim(($booking->contact_first_name ?? '') . ' ' . ($booking->contact_last_name ?? '')) ?: __('Customer', 'yatra'),
            'customer_email'  => $booking->contact_email ?? '',
            'customer_address_lines' => FormatHelper::customerAddressLines($booking),
            'payment_ref'     => $bookingRef,
            'payment_date'    => !empty($booking->created_at) ? mysql2date(get_option('date_format'), (string) $booking->created_at) : '',
            // Reflect the booking's real payment state rather than a fixed
            // "Payment Pending" — a deposit-paid booking is Partially Paid.
            'payment_status'  => $due <= 0.0
                ? __('Paid', 'yatra')
                : ($paid > 0.0 ? __('Partially Paid', 'yatra') : __('Payment Pending', 'yatra')),
            'status_class'    => $due <= 0.0 ? 'paid' : ($paid > 0.0 ? 'partial' : 'pending'),
            'trip_title'      => $trip->title ?? $booking->trip_title ?? __('Trip Booking', 'yatra'),
            'payment_method'  => $this->gatewayLabel(
                $booking->payment_gateway ?? null,
                __('Offline', 'yatra')
            ),
            'booking_ref'     => $bookingRef,
            'travel_date'     => $travelDate,
            'currency_symbol' => $currencySymbol,
            'amount'          => yatra_format_price((float) $due, $currency, false),
            'booking_total'   => yatra_format_price((float) $total, $currency, false),
            'amount_paid'     => yatra_format_price((float) $paid, $currency, false),
            'amount_due'      => yatra_format_price((float) $due, $currency, false),
            'tax_breakdown'   => [],
            'tax_amount'      => yatra_format_price(0.0, $currency, false),
            'subtotal'        => yatra_format_price((float) $total, $currency, false),
            'payment_instructions' => is_array($paymentInstructions) ? $paymentInstructions : [],
        ];

        $pdfBinary = $pdfService->renderTemplateToPdfSafely('pdf/invoice.php', $templateData, [
            'paper' => 'A4',
            'orientation' => 'portrait',
            'default_font' => 'DejaVu Sans',
        ]);

        if ($isPreview) {
            return new WP_REST_Response([
                'success' => true,
                'pdf_data' => base64_encode($pdfBinary),
                'filename' => $filename,
            ]);
        }
        $pdfService->outputPdfDownload($pdfBinary, $filename);
        exit;
    }

    /**
     * May the requester download this booking's documents (voucher, itinerary)?
     *
     * Staff; the booking's owner, as My Account lists bookings; a valid signed
     * invoice_token for this booking or payment; or the guest's own checkout
     * booking_token. A guest booking (no user) has no owner, so a logged-in
     * stranger is refused: it used to skip the check and hand out the PDF.
     *
     * @since 3.3.4
     */
    public static function canAccessBookingDocuments(int $bookingId, WP_REST_Request $request, int $paymentId = 0): bool
    {
        if (current_user_can('manage_options') || current_user_can('yatra_view_bookings')) {
            return true;
        }

        $booking = $bookingId > 0 ? (new BookingRepository())->find($bookingId) : null;
        if (!$booking) {
            return false;
        }

        $currentUserId = (int) get_current_user_id();
        if ($currentUserId > 0 && (new \Yatra\Services\CustomerService())->userOwnsBooking($currentUserId, $booking)) {
            return true;
        }

        $invoiceToken = sanitize_text_field((string) ($request->get_param('invoice_token') ?? ''));
        if ($invoiceToken !== '' && (self::verifyInvoiceToken($invoiceToken, 0, $bookingId)
            || ($paymentId > 0 && self::verifyInvoiceToken($invoiceToken, $paymentId, $bookingId)))) {
            return true;
        }

        $bookingToken = sanitize_text_field((string) ($request->get_param('booking_token') ?? ''));
        if ($bookingToken !== '' && (bool) SettingsService::get('allow_guest_checkout', true)) {
            $session = get_transient($bookingToken);
            if (is_array($session) && (int) ($session['booking_id'] ?? 0) === $bookingId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Download travel voucher PDF for a booking
     */
    public function download_voucher(WP_REST_Request $request)
    {
        $paymentId = (int) $request->get_param('payment_id');
        $isPreview = $request->get_param('preview') === '1';
        $isDownload = $request->get_param('download') === '1';

        if ($paymentId <= 0) {
            return new WP_Error('invalid_payment', __('Invalid payment ID.', 'yatra'), ['status' => 400]);
        }

        // Get payment with booking details
        $payment = $this->paymentRepository->findWithBooking($paymentId);

        if (!$payment) {
            return new WP_Error('payment_not_found', __('Payment not found.', 'yatra'), ['status' => 404]);
        }

        // Staff, the booking's owner, or a token for this booking (guest bookings have no owner).
        if (!self::canAccessBookingDocuments((int) ($payment->booking_id ?? 0), $request, (int) $payment->id)) {
            return get_current_user_id()
                ? new WP_Error('forbidden', __('You do not have permission to access this voucher.', 'yatra'), ['status' => 403])
                : new WP_Error('unauthorized', __('You must be logged in to download vouchers.', 'yatra'), ['status' => 401]);
        }

        // Get trip details if available
        $trip = null;
        if (!empty($payment->trip_id)) {
            $trip = $this->tripRepository->find((int) $payment->trip_id);
        }

        // Get company settings
        $companyName = SettingsService::get('company_name', get_bloginfo('name'));
        $companyAddress = SettingsService::get('company_address', '');
        $companyEmail = SettingsService::get('company_email', get_option('admin_email'));
        $companyPhone = SettingsService::get('company_phone', '');
        $currency = SettingsService::getCurrency();
        $currencySymbol = FormatHelper::getCurrencySymbol($currency);

        // Format dates
        $bookingDate = !empty($payment->created_at) ? mysql2date(get_option('date_format'), (string) $payment->created_at) : '';
        $travelDate = !empty($payment->travel_date) ? mysql2date(get_option('date_format'), (string) $payment->travel_date) : '';
        
        // Return date. Prefer the booking's STORED end_date — that is the actual
        // booked return (it already accounts for a flexible window or a trip
        // duration that changed after the booking was made). Only when no end is
        // stored do we derive it from the trip duration: duration_days is
        // INCLUSIVE, so the offset is (days - 1) — matching
        // BookingRepository::calculateEndDate. A bare "+ duration_days" was one
        // day too far (see ItineraryPdfBuilder).
        $returnDate = '';
        $storedEnd = isset($payment->booking_end_date) ? (string) $payment->booking_end_date : '';
        $travelStart = (string) ($payment->travel_date ?? '');
        if ($storedEnd !== '' && ($travelStart === '' || $storedEnd >= $travelStart)) {
            $returnDate = mysql2date(get_option('date_format'), (string) $storedEnd);
        } else {
            $durationDaysForReturn = (int) ($payment->trip_duration_days ?? ($trip->duration_days ?? 0));
            if (!empty($payment->travel_date) && $durationDaysForReturn > 0) {
                $returnOffset = max(0, $durationDaysForReturn - 1);
                $returnTimestamp = strtotime($payment->travel_date . ' +' . $returnOffset . ' days');
                $returnDate = ($returnTimestamp ? (string) mysql2date(get_option('date_format'), date('Y-m-d', $returnTimestamp)) : '');
            }
        }

        $bookingRef = (string) ($payment->booking_reference ?? $payment->booking_number ?? $payment->reference ?? (string) $paymentId);
        $filename = 'Travel Voucher #' . $bookingRef . '.pdf';

        $pdfService = new PdfService();
        if (!$pdfService->isAvailable()) {
            return new WP_Error(
                'pdf_engine_missing',
                __('Voucher PDF generator is not installed. Please run composer install to install dompdf/dompdf.', 'yatra'),
                ['status' => 500]
            );
        }

        $templateData = [
            'company_name' => $companyName,
            'company_address' => $companyAddress,
            'company_address_lines' => \Yatra\Helpers\FormatHelper::companyAddressLines(),
            'company_email' => $companyEmail,
            'company_phone' => $companyPhone,
            'customer_name' => trim(($payment->contact_first_name ?? '') . ' ' . ($payment->contact_last_name ?? '')) ?: ($payment->customer_name ?? __('Customer', 'yatra')),
            'customer_email' => $payment->contact_email ?? $payment->customer_email ?? '',
            'customer_address_lines' => FormatHelper::customerAddressLines($payment),
            'booking_ref' => $bookingRef,
            'booking_date' => $bookingDate,
            'booking_status' => ucfirst($payment->status ?? 'confirmed'),
            'status_class' => in_array(strtolower((string) ($payment->status ?? '')), ['confirmed', 'completed', 'success'], true) ? 'confirmed' : 
                           (in_array(strtolower((string) ($payment->status ?? '')), ['cancelled'], true) ? 'cancelled' : 'pending'),
            'trip_title' => $trip ? ($trip->title ?? $payment->trip_title ?? __('Trip Booking', 'yatra')) : ($payment->trip_title ?? __('Trip Booking', 'yatra')),
            // Trip duration: prefer the duration columns joined onto the payment
            // row (always present, even if the trip was later soft-deleted),
            // falling back to the loaded trip. There is no `duration` column.
            'trip_duration' => yatra_format_duration(
                (int) ($payment->trip_duration_days ?? ($trip->duration_days ?? 0)),
                isset($payment->trip_duration_nights)
                    ? (int) $payment->trip_duration_nights
                    : (isset($trip->duration_nights) ? (int) $trip->duration_nights : null),
                // Hour-based day tours: hours come from the loaded trip (the payment
                // join carries only days/nights); a soft-deleted trip falls back to days.
                (int) ($trip->duration_hours ?? 0)
            ),
            'trip_difficulty' => $trip ? ($trip->difficulty_name ?? '') : '',
            'departure_location' => $trip ? ($trip->departure_location ?? '') : '',
            'destination' => $trip ? ($trip->destination ?? $payment->destination ?? '') : ($payment->destination ?? ''),
            'travel_date' => $travelDate,
            'return_date' => $returnDate,
            'currency_symbol' => $currencySymbol,
            'total_amount' => yatra_format_price((float) ($payment->booking_total_amount ?? $payment->amount ?? 0), $currency, false),
            'amount_paid' => yatra_format_price((float) ($payment->booking_amount_paid ?? $payment->amount ?? 0), $currency, false),
            'amount_due' => yatra_format_price((float) ($payment->booking_amount_due ?? 0), $currency, false),
            'traveler_count' => (int) ($payment->traveler_count ?? 1),
        ];

        $pdfBinary = $pdfService->renderTemplateToPdfSafely('pdf/voucher.php', $templateData, [
            'paper' => 'A4',
            'orientation' => 'portrait',
            'default_font' => 'DejaVu Sans',
        ]);

        if ($isPreview) {
            // For preview, return PDF as inline display
            return new WP_REST_Response([
                'success' => true,
                'pdf_data' => base64_encode($pdfBinary),
                'filename' => $filename,
            ]);
        } else {
            // For download, output PDF as download
            $pdfService->outputPdfDownload($pdfBinary, $filename);
            exit;
        }
    }

    /**
     * GET /payments/{payment_id}/itinerary - Download travel itinerary for a payment
     */
    public function download_itinerary(WP_REST_Request $request)
    {
        $paymentId = (int) $request->get_param('payment_id');
        $isPreview = $request->get_param('preview') === '1';
        $isDownload = $request->get_param('download') === '1';

        if ($paymentId <= 0) {
            return new WP_Error('invalid_payment', __('Invalid payment ID.', 'yatra'), ['status' => 400]);
        }

        // Get payment with booking details
        $payment = $this->paymentRepository->findWithBooking($paymentId);

        if (!$payment) {
            return new WP_Error('payment_not_found', __('Payment not found.', 'yatra'), ['status' => 404]);
        }

        // Staff, the booking's owner, or a token for this booking (guest bookings have no owner).
        if (!self::canAccessBookingDocuments((int) ($payment->booking_id ?? 0), $request, (int) $payment->id)) {
            return get_current_user_id()
                ? new WP_Error('forbidden', __('You do not have permission to access this itinerary.', 'yatra'), ['status' => 403])
                : new WP_Error('unauthorized', __('You must be logged in to download itineraries.', 'yatra'), ['status' => 401]);
        }

        // Delegate all the template-data composition + PDF rendering to
        // the shared ItineraryPdfBuilder so the booking-side path
        // (BookingsController::renderItineraryFromBookingData) and this
        // payment-side path produce IDENTICAL PDFs from the same input.
        $builder = new \Yatra\Services\ItineraryPdfBuilder();
        if (!$builder->pdfService()->isAvailable()) {
            return new WP_Error(
                'pdf_engine_missing',
                __('Itinerary PDF generator is not installed. Please run composer install to install dompdf/dompdf.', 'yatra'),
                ['status' => 500]
            );
        }

        $bookingRef = !empty($payment->booking_id)
            ? 'YTR-' . strtoupper(str_pad((string) $payment->booking_id, 8, '0', STR_PAD_LEFT))
            : 'PENDING';
        $filename = 'Travel-Itinerary-' . $bookingRef . '.pdf';

        $pdfBinary = $builder->buildFromPaymentRecord($payment);

        if ($isPreview) {
            return new WP_REST_Response([
                'success' => true,
                'pdf_data' => base64_encode($pdfBinary),
                'filename' => $filename,
            ]);
        }

        $builder->pdfService()->outputPdfDownload($pdfBinary, $filename);
        exit;
    }

    /**
     * Default invoice-token TTL — 1 year. Customers download invoices
     * for tax/expense reports months later, so a short TTL would hurt
     * legitimate use. The TTL is still meaningful as defense-in-depth:
     * a leaked link (forwarded email, posted in a help-desk ticket,
     * cached by a public mail relay) eventually expires.
     *
     * Filterable via `yatra_invoice_token_ttl_seconds` so operators
     * can tighten or loosen on a per-site basis.
     */
    private const INVOICE_TOKEN_DEFAULT_TTL = 365 * 86400;

    /**
     * Issue a stateless, signed token that grants access to a single
     * payment's invoice. v2 format embeds an issued-at timestamp so
     * tokens have a defined expiry window — older v1 tokens (no
     * expiry component) are still honored by verifyInvoiceToken() so
     * pre-existing confirmation emails don't break.
     *
     * v2 format: `v2.<iat>.<hmac>` where hmac signs `paymentId|bookingId|iat`.
     * v1 format: bare `<hmac>` over `paymentId|bookingId` (legacy).
     *
     * The token is bound to the payment id + booking id and signed
     * with the WP auth salt, so it cannot be forged without the site
     * secret. It is safe to embed in the confirmation page link so
     * guests (or users who logged out after checkout) can still
     * download their invoice without a session.
     */
    public static function issueInvoiceToken(int $paymentId, int $bookingId): string
    {
        // $paymentId === 0 denotes a booking-scoped (pro-forma) invoice token —
        // used for offline/unpaid bookings that have no payment row yet.
        if ($paymentId < 0 || $bookingId <= 0) {
            return '';
        }
        $iat = time();
        $hmac = hash_hmac(
            'sha256',
            $paymentId . '|' . $bookingId . '|' . $iat,
            wp_salt('auth') . '|yatra_invoice'
        );
        return 'v2.' . $iat . '.' . $hmac;
    }

    /**
     * Verify a token previously issued by self::issueInvoiceToken().
     *
     * Accepts both formats:
     *   - v2 (`v2.<iat>.<hmac>`): validates HMAC + checks token age
     *     against the configured TTL.
     *   - v1 (bare hmac, no expiry): legacy tokens already in the
     *     wild via prior confirmation emails. We accept them
     *     indefinitely — those URLs were already issued and revoking
     *     them now would break existing customer bookmarks.
     */
    public static function verifyInvoiceToken(string $token, int $paymentId, int $bookingId): bool
    {
        // $paymentId === 0 = booking-scoped (pro-forma) token; see issueInvoiceToken().
        if ($token === '' || $paymentId < 0 || $bookingId <= 0) {
            return false;
        }

        // v2 path — token starts with the version prefix.
        if (strncmp($token, 'v2.', 3) === 0) {
            $parts = explode('.', $token);
            if (\count($parts) !== 3) return false;
            $iatStr = $parts[1];
            $providedHmac = $parts[2];
            if (!ctype_digit($iatStr)) return false;
            $iat = (int) $iatStr;

            $expectedHmac = hash_hmac(
                'sha256',
                $paymentId . '|' . $bookingId . '|' . $iat,
                wp_salt('auth') . '|yatra_invoice'
            );
            if (!hash_equals($expectedHmac, $providedHmac)) {
                return false;
            }

            $ttl = (int) apply_filters(
                'yatra_invoice_token_ttl_seconds',
                self::INVOICE_TOKEN_DEFAULT_TTL
            );
            if ($ttl > 0 && (time() - $iat) > $ttl) {
                return false;
            }
            return true;
        }

        // v1 legacy path — bare HMAC over (paymentId|bookingId).
        // Kept for confirmation emails already sent before the v2
        // upgrade landed. New code paths always issue v2.
        $expectedLegacy = hash_hmac(
            'sha256',
            $paymentId . '|' . $bookingId,
            wp_salt('auth') . '|yatra_invoice'
        );
        return hash_equals($expectedLegacy, $token);
    }
}
