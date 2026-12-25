<?php

declare(strict_types=1);

namespace Yatra\Controllers;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Yatra\Repositories\TravellerRepository;
use Yatra\Repositories\CustomerRepository;
use Yatra\Repositories\TripRepository;
use Yatra\Repositories\BookingRepository;
use Yatra\Services\SettingsService;
use Yatra\Services\TransactionalEmailTemplateService;
use Yatra\Services\EmailService;
use Yatra\Services\DepartureService;
use Yatra\Services\AvailabilityService;
use Yatra\Services\CalculationService;
use Yatra\Repositories\DepartureRepository;
use Yatra\Repositories\BookingDepartureRepository;
use Yatra\PaymentGateways\GatewayUserMessages;
use Yatra\PaymentGateways\PaymentGatewayRegistry;
use Yatra\Utils\Logger;

/**
 * Booking Session REST API Controller
 * Manages booking session data via REST API
 */
class BookingSessionController extends BaseController
{
    /**
     * Checkout runs the `yatra_checkout_pre_create_error` filter (3.3.0+).
     * Yatra Pro checks this before relying on it.
     */
    public const SUPPORTS_PRE_CREATE_CHECK = true;

    /**
     * @var TravellerRepository
     */
    private TravellerRepository $travellerRepository;

    /**
     * @var CustomerRepository
     */
    private CustomerRepository $customerRepository;

    /**
     * @var TripRepository
     */
    private TripRepository $tripRepository;

    /**
     * @var BookingRepository
     */
    private BookingRepository $bookingRepository;

    /**
     * @var DepartureService
     */
    private DepartureService $departureService;

    /**
     * @var AvailabilityService
     */
    private AvailabilityService $availabilityService;

    /**
     * @var \Yatra\Repositories\DiscountRepository
     */
    private $discountRepository;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->travellerRepository = new TravellerRepository();
        $this->customerRepository = new CustomerRepository();
        $this->tripRepository = new TripRepository();
        $this->bookingRepository = new BookingRepository();
        $this->departureService = new DepartureService(
            new DepartureRepository(),
            new \Yatra\Repositories\BookingDepartureRepository(),
            $this->bookingRepository,
            $this->tripRepository
        );
        $this->availabilityService = new AvailabilityService(
            new \Yatra\Repositories\AvailabilityRepository()
        );
        $this->discountRepository = new \Yatra\Repositories\DiscountRepository();
    }

    /**
     * Set while another booking of the same checkout is created (Yatra Pro's
     * multi-trip cart): its session, and whether to skip starting a payment
     * (one payment for all the bookings is taken on the first one).
     *
     * @var array{session: array, defer_payment: bool}|null
     */
    private static ?array $linkedCheckout = null;

    /**
     * Create one more booking within a checkout that has already been
     * submitted and checked (CSRF nonce, reCAPTCHA, required fields) for its
     * first booking — e.g. the other trips of a multi-trip cart.
     *
     * Runs the normal checkout for that trip (availability, capacity, price,
     * customer, travellers, emails, status) with the given session; only the
     * one-time checks of the original request are not repeated. Not reachable
     * over REST: PHP callers only.
     *
     * @param array $session      A booking session for this trip (as created by POST /booking/session).
     * @param array $data         The checkout form data to use (contact, payment method, travellers…).
     * @param bool  $deferPayment Don't start an online payment for this booking.
     * @return array{status:int, body:array}
     * @since 3.2.0
     */
    public static function createLinkedBooking(array $session, array $data, bool $deferPayment): array
    {
        if (self::$linkedCheckout !== null) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'Nested linked checkout.']];
        }
        self::$linkedCheckout = ['session' => $session, 'defer_payment' => $deferPayment];
        try {
            unset($data['booking_token'], $data['recaptcha_token']);
            $request = new WP_REST_Request('POST', '/yatra/v1/booking/create');
            $request->set_header('Content-Type', 'application/json');
            $request->set_header('X-Yatra-Booking-Nonce', wp_create_nonce('yatra_booking_action'));
            $request->set_body((string) wp_json_encode($data));
            $response = (new self())->create_booking($request);

            return ['status' => (int) $response->get_status(), 'body' => (array) $response->get_data()];
        } finally {
            self::$linkedCheckout = null;
        }
    }

    /**
     * Public permission callback for REST API routes
     * Allows public access to booking endpoints
     * 
     * Removes cookie validation to prevent "Cookie check failed" errors for logged-out users
     */
    public function public_permission_callback(?WP_REST_Request $request = null): bool
    {
        // Remove cookie validation requirement for this endpoint
        // This allows guest users to access the endpoint without nonce validation
        remove_filter('rest_authentication_errors', 'rest_cookie_check_errors', 100);
        return true;
    }

    /**
     * REST API namespace
     */
    protected string $namespace = 'yatra/v1';

    /**
     * Register REST API routes
     */
    public function register_routes(): void
    {
        // Set booking session
        register_rest_route($this->namespace, '/booking/session', [
            'methods' => 'POST',
            'callback' => [$this, 'set_session'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);

        // Get booking session
        register_rest_route($this->namespace, '/booking/session', [
            'methods' => 'GET',
            'callback' => [$this, 'get_session'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);

        // Clear booking session
        register_rest_route($this->namespace, '/booking/session', [
            'methods' => 'DELETE',
            'callback' => [$this, 'clear_session'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);

        // Get trip data for booking
        register_rest_route($this->namespace, '/booking/trip/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_trip_for_booking'],
            'permission_callback' => [$this, 'public_permission_callback'],
            'args' => [
                'id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        // Create booking
        register_rest_route($this->namespace, '/booking/create', [
            'methods' => 'POST',
            'callback' => [$this, 'create_booking'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);

        // Verify a guest's booking email via magic-link token.
        // Public + GET so the customer's browser can hit it from a
        // plain email-client link. The token itself carries the
        // authorisation (HMAC-signed); permission_callback is
        // intentionally open. On success the booking transitions to
        // 'pending' and the browser is redirected to the continuation
        // URL (where the customer completes payment as normal).
        register_rest_route($this->namespace, '/booking/verify-email', [
            'methods' => 'GET',
            'callback' => [$this, 'verify_email'],
            'permission_callback' => '__return_true',
            'args' => [
                'token' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);
        
        // Apply coupon code
        register_rest_route($this->namespace, '/booking/coupon/apply', [
            'methods' => 'POST',
            'callback' => [$this, 'apply_coupon'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);
        
        // Remove coupon code
        register_rest_route($this->namespace, '/booking/coupon/remove', [
            'methods' => 'POST',
            'callback' => [$this, 'remove_coupon'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);
        
        // Calculate booking summary (AJAX endpoint for dynamic updates)
        register_rest_route($this->namespace, '/booking/summary', [
            'methods' => 'POST',
            'callback' => [$this, 'calculate_summary'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);
        
        // Complete payment for client-side gateways (Square, etc.)
        register_rest_route($this->namespace, '/payment/(?P<gateway>[a-z_]+)/complete', [
            'methods' => 'POST',
            'callback' => [$this, 'complete_gateway_payment'],
            'permission_callback' => [$this, 'public_permission_callback'],
        ]);
    }
    
    /**
     * Complete payment for client-side payment gateways
     * Used by Square, and other gateways that tokenize on client
     */
    public function complete_gateway_payment(WP_REST_Request $request): WP_REST_Response
    {
        $gateway_id = sanitize_key((string) $request->get_param('gateway'));
        $data = $request->get_json_params();
        if (!is_array($data)) {
            $data = [];
        }

        $booking_id      = (int) ($data['booking_id'] ?? 0);
        $source_id       = sanitize_text_field((string) ($data['source_id'] ?? ''));
        $client_amount   = (float) ($data['amount'] ?? 0);
        $client_currency = sanitize_text_field((string) ($data['currency'] ?? 'USD'));

        if ($booking_id <= 0 || $source_id === '') {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Missing required payment data.', 'yatra'),
            ], 400);
        }

        $bookingRepository = new \Yatra\Repositories\BookingRepository();
        $booking = $bookingRepository->find($booking_id);

        // Resolve the guest booking-session token (body first, then ?booking_token=),
        // exactly as the other booking-session endpoints do.
        $booking_token = '';
        if (!empty($data['booking_token']) && is_string($data['booking_token'])) {
            $booking_token = sanitize_text_field((string) $data['booking_token']);
        } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
            $booking_token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
        }

        // H-1: ownership gate (monitor-first). An honest caller either owns the
        // booking (logged-in user / admin) or carries the booking_token bound to
        // it; only a stranger targeting someone else's booking_id is rejected.
        // In monitor mode this just logs and proceeds (zero behaviour change).
        if (!$this->requesterOwnsBooking($booking_id, $booking, $booking_token)) {
            if (\Yatra\Security\Guard::denied('payment_complete_ownership', [
                'booking_id' => $booking_id,
                'user'       => get_current_user_id(),
                'gateway'    => $gateway_id,
            ])) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('You are not allowed to complete this payment.', 'yatra'),
                ], 403);
            }
        }

        // H-1: server-authoritative amount/currency. Honest clients already send
        // the booking's due amount, so this is invisible to them; it removes the
        // ability to tamper the charged amount. Override only when enforcing.
        $amount   = $client_amount;
        $currency = $client_currency;
        if ($booking) {
            $server_amount = (float) ($booking->amount_due ?? 0);
            if ($server_amount <= 0) {
                $server_amount = (float) ($booking->total_amount ?? 0);
            }
            // Paying a payment link: its amount, not the whole balance.
            if (function_exists('yatra_get_remaining_session')
                && (int) yatra_get_remaining_session('booking_id', 0) === (int) $booking_id
                && (string) yatra_get_remaining_session('payment_link_id', '') !== '') {
                $link_amount = \Yatra\Services\PaymentLinkService::openAmount($booking, (string) yatra_get_remaining_session('payment_link_id', ''));
                if ($link_amount !== null) {
                    $server_amount = $link_amount;
                }
            }
            $server_currency = (string) ($booking->currency ?? $client_currency);

            if ($server_amount > 0) {
                $mismatch = abs($server_amount - $client_amount) > 0.001
                    || ($client_currency !== '' && $server_currency !== ''
                        && strcasecmp($client_currency, $server_currency) !== 0);

                if ($mismatch) {
                    \Yatra\Security\Guard::flag('payment_complete_amount_mismatch', [
                        'booking_id'    => $booking_id,
                        'client_amount' => $client_amount,
                        'server_amount' => $server_amount,
                    ]);
                }

                if (\Yatra\Security\Guard::enforcing()) {
                    $amount   = $server_amount;
                    $currency = $server_currency;
                }
            }
        }

        // Get the gateway
        $registry = \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance();
        $gateway = $registry->get($gateway_id);

        if (!$gateway) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Invalid payment gateway.', 'yatra'),
            ], 400);
        }

        // Check if gateway has createPayment method
        if (!method_exists($gateway, 'createPayment')) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Gateway does not support this payment method.', 'yatra'),
            ], 400);
        }

        // Create the payment
        $result = $gateway->createPayment([
            'source_id' => $source_id,
            'booking_id' => $booking_id,
            'amount' => $amount,
            'currency' => $currency,
        ]);

        if (!$result['success']) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $result['error'] ?? __('Payment failed.', 'yatra'),
            ], 400);
        }

        $transaction_id = (string) ($result['transaction_id'] ?? '');

        // Update booking payment status
        if ($booking) {
            $paymentRepository = new \Yatra\Repositories\PaymentRepository();

            // Idempotency guard: never double-record the same gateway transaction
            // for the same booking (e.g. a retried submit or a webhook racing this
            // call). Safe always-on — only blocks a duplicate, never a first payment.
            $alreadyRecorded = false;
            if ($transaction_id !== '' && method_exists($paymentRepository, 'findByTransactionId')) {
                $existing = $paymentRepository->findByTransactionId($transaction_id);
                $alreadyRecorded = $existing && (int) ($existing->booking_id ?? 0) === $booking_id;
            }

            if (!$alreadyRecorded) {
                // Record the payment using PaymentRepository
                $paymentRepository->create([
                    'booking_id' => $booking_id,
                    'amount' => $amount,
                    'currency' => $currency,
                    'gateway' => $gateway_id,
                    'transaction_id' => $transaction_id,
                    'status' => ($result['status'] ?? 'completed') === 'completed' ? 'completed' : 'pending',
                ]);

                // Update booking status if payment is complete
                if (($result['status'] ?? 'completed') === 'completed') {
                    // Get total paid amount
                    $total_paid = $paymentRepository->getTotalPaidForBooking($booking_id);
                    $total_amount = (float) $booking->total_amount;

                    if ($total_paid >= $total_amount) {
                        // Fully paid. Respect the Auto-Confirm mode (same as every
                        // other payment-completion path) — only confirm when the
                        // mode is 'online' or 'all'; otherwise record the payment
                        // and leave the booking pending for manual confirmation.
                        $prevStatus = (string) ($booking->status ?? 'pending');
                        if (\yatra_should_confirm_booking_on_payment(true, (int) $booking_id)) {
                            $bookingRepository->update($booking_id, ['status' => 'confirmed', 'payment_status' => 'paid']);
                            \yatra_trigger_booking_confirmed((int) $booking_id, $prevStatus, true);
                        } else {
                            $bookingRepository->update($booking_id, ['payment_status' => 'paid']);
                        }
                    } else {
                        $bookingRepository->update($booking_id, ['payment_status' => 'partial']);
                    }
                }
            }
        }

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Payment completed successfully.', 'yatra'),
            'data' => [
                'transaction_id' => $transaction_id,
                'status' => $result['status'] ?? 'completed',
            ],
        ]);
    }

    /**
     * Ownership check for booking-session mutations (H-1 / M-2).
     *
     * Mirrors {@see \Yatra\Controllers\PaymentGatewayController::get_payment_status()}:
     *  - admins always pass;
     *  - a registered-user booking requires the owning user;
     *  - a guest booking (user_id NULL/0) requires the short-lived booking_token
     *    transient whose stored `booking_id` matches — i.e. the same browser that
     *    started this checkout. Honest guests always carry that token in the URL.
     *
     * @param object|null $booking Booking row, or null when not found.
     */
    private function requesterOwnsBooking(int $bookingId, $booking, string $bookingToken): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }

        if (!$booking) {
            return false;
        }

        $bookingUserId = (int) ($booking->user_id ?? 0);
        $currentUserId = (int) get_current_user_id();

        if ($bookingUserId > 0) {
            return $currentUserId === $bookingUserId;
        }

        // Guest booking: prove possession of the booking-session token bound to it.
        if ($bookingToken !== '') {
            $session = get_transient($bookingToken);
            if (is_array($session) && (int) ($session['booking_id'] ?? 0) === $bookingId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set booking session data
     * Supports full creation (requires trip_id) or partial updates (travelers, traveler_counts)
     */
    public function set_session(WP_REST_Request $request): WP_REST_Response
    {
        // Ensure session is started for REST API requests
        yatra_start_session();

        $data = $request->get_json_params();

        // M-2: restore CSRF protection stripped by public_permission_callback.
        if (($blocked = $this->guardPublicBookingMutation($request, $data)) !== null) {
            return $blocked;
        }

        // Check if this is a partial update (updating travelers or services in existing session)
        $existing_session = yatra_get_booking_session();

        // REST requests don't always carry PHPSESSID into the WP session scope,
        // so for partial updates (where the JS only sends e.g.
        // `additional_services: [1]`) we may end up with an empty
        // `$existing_session` here and incorrectly bounce to the "trip_id
        // required" guard below. Same fix as create_booking: when the page
        // URL has a `?booking_token=…` (or the body carries it), look up the
        // matching transient and treat it as the session. Without this, every
        // service-toggle returns 400.
        if (empty($existing_session) || empty($existing_session['trip_id'])) {
            $token = null;
            if (!empty($data['booking_token']) && is_string($data['booking_token'])) {
                $token = sanitize_text_field((string) $data['booking_token']);
            } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
                $token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
            }
            if ($token) {
                $transient_data = get_transient($token);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $existing_session = $transient_data;
                    // CRITICAL: also seed $_SESSION with the rehydrated data
                    // AND the original token so yatra_set_booking_session()
                    // (called below in the partial-update branch) writes the
                    // updated session BACK into the same transient. Without
                    // this, the helper generates a fresh random token and
                    // writes to a different transient — the user's URL token
                    // never gets the new selection persisted, and the next
                    // refresh shows stale data.
                    $_SESSION['yatra_booking'] = $existing_session;
                    $_SESSION['yatra_booking_token'] = $token;
                }
            }
        }

        $is_partial_update = empty($data['trip_id']) && !empty($existing_session['trip_id']) &&
                             (isset($data['travelers']) || isset($data['traveler_counts']) || isset($data['additional_services'])
                              || array_key_exists('accommodation', (array) $data) || array_key_exists('travel_insurance', (array) $data));
        
        if ($is_partial_update) {
            // Partial update: merge new data with existing session
            if (isset($data['travelers'])) {
                $existing_session['travelers'] = max(1, (int) $data['travelers']);
            }
            if (isset($data['traveler_counts']) && is_array($data['traveler_counts'])) {
                $existing_session['traveler_counts'] = $data['traveler_counts'];
                // Recalculate total travelers from counts
                $existing_session['travelers'] = max(1, array_sum(array_map('intval', $data['traveler_counts'])));
            }
            // Handle additional services selection
            if (isset($data['additional_services']) && is_array($data['additional_services'])) {
                $existing_session['additional_services'] = array_map('intval', $data['additional_services']);
            }
            // Accommodation option / travel insurance answer (3.3).
            if (array_key_exists('accommodation', (array) $data) && (is_scalar($data['accommodation']) || $data['accommodation'] === null)) {
                $existing_session['accommodation'] = sanitize_key((string) $data['accommodation']);
            }
            if (array_key_exists('travel_insurance', (array) $data)) {
                $existing_session['travel_insurance'] = \Yatra\Services\CheckoutChoiceService::insuranceAnswer(
                    is_scalar($data['travel_insurance']) || is_bool($data['travel_insurance']) ? $data['travel_insurance'] : null
                );
            }
            
            // Recalculate taxes for partial updates
            $trip_id = (int) ($existing_session['trip_id'] ?? 0);
            $trip_price = (float) ($existing_session['trip_price'] ?? $existing_session['base_price'] ?? 0);
            $travelers_count = (int) ($existing_session['travelers'] ?? 1);
            $additional_services = $existing_session['additional_services'] ?? [];
            $travel_date = (string) ($existing_session['travel_date'] ?? '');
            $departure_time = (string) ($existing_session['departure_time'] ?? '');
            
            // Calculate base amount - handle traveler-based pricing
            $base_amount = 0;
            $pricing_type = $existing_session['pricing_type'] ?? 'regular';
            $price_types = $existing_session['price_types'] ?? [];
            $traveler_counts = $existing_session['traveler_counts'] ?? [];
            
            if ($pricing_type === 'traveler_based' && !empty($price_types)) {
                // Calculate for traveler-based pricing
                foreach ($price_types as $pt) {
                    $pt = (array) $pt;
                    $category_id = $pt['category_id'] ?? 0;
                    $pricing_mode = $pt['pricing_mode'] ?? 'per_person';
                    $category_price = isset($pt['effective_price']) ? (float) $pt['effective_price'] : \Yatra\Services\TripPricingService::resolveCategoryEffectivePrice($pt);
                    $count = isset($traveler_counts[$category_id]) ? (int) $traveler_counts[$category_id] : 0;
                    
                    if ($pricing_mode === 'per_group') {
                        // Per group: charge flat price once if any travelers in this category
                        if ($count > 0) {
                            $base_amount += $category_price;
                        }
                    } else {
                        // Per person: charge per traveler
                        $base_amount += $category_price * $count;
                    }
                }
            } else {
                // Regular pricing
                $base_amount = $trip_price * $travelers_count;
            }
            
            // Use CalculationService for pricing (fetches trip data from database)
            $calculationService = new CalculationService();
            $pricing = $calculationService->calculatePricing([
                'trip_id'           => $trip_id,
                'travelers_count'   => $travelers_count,
                'traveler_counts'   => $traveler_counts,
                'travel_date'       => $travel_date,
                'departure_time'    => $departure_time,
                'selected_services' => $additional_services,
                'coupon_code'       => '',
                'payment_method'    => 'full',
            ]);
            $subtotal = (float) ($pricing['subtotal'] ?? $base_amount);
            $total_with_tax = (float) ($pricing['final_total'] ?? $subtotal);
            $tax_calculation = (array) ($pricing['tax_calculation'] ?? []);
            $services_cost = (float) ($pricing['services_cost'] ?? $pricing['services_total'] ?? 0);
            
            // Note: Pricing is calculated on-demand via CalculationService, not stored in session
            
            $existing_session['timestamp'] = time();
            
            // Save updated session
            yatra_set_booking_session($existing_session);
            
            return new WP_REST_Response([
                'success' => true,
                'message' => __('Booking session updated.', 'yatra'),
                'data' => $existing_session,
            ]);
        }

        if (empty($data['trip_id'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Trip ID is required.', 'yatra'),
            ], 400);
        }

        // Validate trip exists
        $trip = $this->tripRepository->findPublished((int) $data['trip_id']);

        if (!$trip) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Trip not found.', 'yatra'),
            ], 404);
        }

        // A trip booked elsewhere (custom booking link) or enquiry-only can't
        // start a Yatra checkout, whatever the browser sends. A balance
        // payment of an existing booking is not a new booking. @since 3.3.0
        if (empty($data['is_remaining_payment']) && function_exists('yatra_trip_booking_closed_reason')) {
            $closedReason = yatra_trip_booking_closed_reason($trip);
            if ($closedReason !== '') {
                return new WP_REST_Response([
                    'success' => false,
                    'code' => 'booking_closed',
                    'message' => $closedReason === 'external'
                        ? __('This trip is booked on another website. Please use the booking link on the trip page.', 'yatra')
                        : __('This trip is available for enquiry only.', 'yatra'),
                ], 400);
            }
        }

        global $wpdb;
        
        // Get availability-specific data if date provided
        $availability = null;
        // availability_id may be numeric (manual date row) or a synthetic string (rule/default).
        // Keep it as string in session and only cast to int when it is numeric.
        $availability_id = !empty($data['availability_id']) ? sanitize_text_field((string) $data['availability_id']) : null;
        $travel_date = !empty($data['travel_date']) ? sanitize_text_field($data['travel_date']) : '';
        $departure_time = !empty($data['departure_time']) ? sanitize_text_field($data['departure_time']) : '';
        
        // Use centralized AvailabilityResolutionService to get resolved availability
        // Priority: Availability Dates → Recurring Rules → Trip Default (specific rows override patterns)
        // Pass departure_time for day tours with multiple time slots on the same date
        $availability = null;
        if ($travel_date) {
            try {
                $resolutionService = new \Yatra\Services\AvailabilityResolutionService();
                $availability = $resolutionService->resolveAvailabilityForDate(
                    (int) $data['trip_id'],
                    $travel_date,
                    $departure_time ?: null
                );
                
                if ($availability) {
                    $data['availability_id'] = $availability->id;
                    $data['seats_available'] = $availability->seats_available;
                    $data['seats_total'] = $availability->seats_total;
                }
            } catch (\Exception $e) {
                $availability = null;
            }
        }
        
        // Resolve pricing_type and price_types via centralized TripPricingService
        // Priority: frontend data → availability → trip defaults
        $pricing_type = !empty($data['pricing_type'])
            ? sanitize_text_field($data['pricing_type'])
            : \Yatra\Services\TripPricingService::resolvePricingType($trip);
        
        $price_types = [];
        
        // First priority: price_types sent from frontend (from availability card)
        if (!empty($data['price_types']) && is_array($data['price_types'])) {
            $price_types = $data['price_types'];
        }
        // Second priority: availability price_types (already includes trip fallback from AvailabilityResolutionService)
        elseif ($availability && !empty($availability->price_types)) {
            $price_types = is_array($availability->price_types) ? $availability->price_types : [];
        }
        // Third priority: trip's price_types via centralized normalizer
        if (empty($price_types)) {
            $price_types = \Yatra\Services\TripPricingService::resolvePriceTypes($trip);
        }
        // Auto-detect traveler_based if price_types are present
        if (!empty($price_types) && $pricing_type === 'regular') {
            $pricing_type = 'traveler_based';
        }
        // NOTE: Actual pricing calculation is handled entirely by CalculationService below
        
        // Enrich price_types with category labels if needed (some might already have them from frontend)
        if (!empty($price_types)) {
            $needsEnrichment = false;
            foreach ($price_types as $pt) {
                $pt = (array) $pt;
                if (empty($pt['category_label']) && !empty($pt['category_id'])) {
                    $needsEnrichment = true;
                    break;
                }
            }
            
            if ($needsEnrichment) {
                $categoryIds = array_filter(array_map(function($p) {
                    $p = (array) $p;
                    return isset($p['category_id']) ? (int) $p['category_id'] : null;
                }, $price_types));
                
                if (!empty($categoryIds)) {
                    // Use AvailabilityService to get traveler categories
                    $cats = $this->availabilityService->getTravelerCategories($categoryIds);
                    
                    $catIndex = [];
                    foreach ($cats as $cat) {
                        $catIndex[(int) $cat->id] = $cat;
                    }
                    
                    foreach ($price_types as &$pt) {
                        $pt = (array) $pt;
                        $catId = isset($pt['category_id']) ? (int) $pt['category_id'] : null;
                        if ($catId && isset($catIndex[$catId]) && empty($pt['category_label'])) {
                            $cat = $catIndex[$catId];
                            $pt['category_label'] = $cat->label;
                            $pt['category_slug'] = $cat->slug;
                            $pt['age_min'] = $cat->age_min ? (int) $cat->age_min : null;
                            $pt['age_max'] = $cat->age_max ? (int) $cat->age_max : null;
                        }
                        // Ensure effective price is set via centralized resolver
                        if (!isset($pt['effective_price'])) {
                            $pt['effective_price'] = \Yatra\Services\TripPricingService::resolveCategoryEffectivePrice($pt);
                        }
                    }
                }
            }
        }
        
        // Parse traveler_counts if provided (for traveler-based pricing)
        $traveler_counts = [];
        if (!empty($data['traveler_counts']) && is_array($data['traveler_counts'])) {
            $traveler_counts = $data['traveler_counts'];
        }
        
        // Calculate total travelers
        $travelers_count = isset($data['travelers']) ? (int) $data['travelers'] : 0;
        if (!empty($traveler_counts)) {
            $travelers_count = array_sum(array_map('intval', $traveler_counts));
        }

        if ($travelers_count < 1) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Please select at least 1 traveler to continue.', 'yatra'),
            ], 400);
        }

        $min_travelers_error = $this->validateMinTravelers($trip, $travelers_count);
        if ($min_travelers_error !== null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $min_travelers_error,
            ], 400);
        }

        // Determine if day trip - prefer frontend value, fallback to trip duration
        $is_day_trip = isset($data['is_day_trip']) ? (bool) $data['is_day_trip'] : (($trip->duration_days ?? 1) <= 1);
        
        // Get additional services from request (selected in popup)
        $additional_services = [];
        if (!empty($data['additional_services']) && is_array($data['additional_services'])) {
            $additional_services = array_map('intval', $data['additional_services']);
        }
        
        // Resolve enabled gateways for this session (use registry to respect availability)
        $gatewayRegistry = PaymentGatewayRegistry::getInstance();
        $availableGateways = $gatewayRegistry->getForCheckout();
        $enabled_gateways = [];
        foreach ($availableGateways as $gateway) {
            if (!empty($gateway['id'])) {
                $enabled_gateways[$gateway['id']] = $gateway;
            }
        }
        // Fallback: if registry returned nothing, use saved settings gateways
        if (empty($enabled_gateways)) {
            $settings_gateways = SettingsService::get('payment_gateways', []);
            if (is_array($settings_gateways)) {
                $enabled_gateways = $settings_gateways;
            }
        }

        // Use CalculationService as single source of truth for all pricing
        $calculationService = new CalculationService();
        $pricing = $calculationService->calculatePricing([
            'trip_id'           => (int) $trip->id,
            'travelers_count'   => $travelers_count,
            'traveler_counts'   => $traveler_counts,
            'travel_date'       => $travel_date,
            'departure_time'    => $departure_time,
            'selected_services' => $additional_services,
            'availability_id'   => $availability_id ? (int) $availability_id : null,
            'coupon_code'       => '',
            'payment_method'    => 'full',
        ]);

        // Resolve pricing_mode / group-size limits authoritatively from the
        // TravelerCategory before persisting, so the checkout breakdown (which
        // reads these session price_types) renders a per-group category as a
        // flat charge. Per-person categories are unchanged.
        $price_types = \Yatra\Services\TripPricingService::applyCategoryPricingMeta($price_types);

        // Prepare session data - essential trip data (pricing fetched from database on-demand)
        $session_data = [
            'trip_id' => (int) $trip->id,
            'trip_title' => $trip->title,
            'trip_slug' => $trip->slug,
            'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
            'min_travelers' => (int) ($trip->min_travelers ?: 1),
            'max_travelers' => (int) ($trip->max_travelers ?: 20),
            'duration_days' => (int) ($trip->duration_days ?: 1),
            'travelers' => $travelers_count,
            'travel_date' => $travel_date,
            'departure_time' => $departure_time,
            'timestamp' => time(),
            // Availability-specific data
            'availability_id' => $availability_id,
            'pricing_type' => $pricing['pricing_type'] ?? $pricing_type,
            'price_types' => $price_types,
            'traveler_counts' => $traveler_counts,
            'is_day_trip' => $is_day_trip,
            // Additional services (selected in popup)
            'additional_services' => $additional_services,
            // Payment gateways available for checkout UI
            'enabled_gateways' => $enabled_gateways,
            // Note: NO pricing data stored - fetched from database on-demand via CalculationService
        ];

        if (!empty($data['is_remaining_payment'])) {
            $session_data['is_remaining_payment'] = true;
            $session_data['existing_booking_id'] = (int) ($data['existing_booking_id'] ?? 0);
            $session_data['booking_reference'] = $data['booking_reference'] ?? '';
            $session_data['remaining_amount'] = isset($data['remaining_amount']) ? (float) $data['remaining_amount'] : null;
            $session_data['amount_paid'] = isset($data['amount_paid']) ? (float) $data['amount_paid'] : null;
            $session_data['total_amount'] = isset($data['total_amount']) ? (float) $data['total_amount'] : null;
        }

        // Reset any previous session to avoid stale flags
        yatra_clear_booking_session();

        // Set session
        yatra_set_booking_session($session_data);
        
        // Get the booking token directly from session (it's added by yatra_set_booking_session)
        yatra_start_session();
        $booking_token = $_SESSION['yatra_booking_token'] ?? null;
        
                
        // Fire hook when trip is added to booking session (for Pro modules)
        do_action('yatra_trip_added_to_session', $session_data['trip_id'], $session_data);

        // Get redirect URL
        $redirect_url = yatra_get_checkout_url();
        
        // Add booking token to URL for REST API → page load session restoration
        if ($booking_token) {
            $redirect_url = add_query_arg('booking_token', $booking_token, $redirect_url);
        }
        
        // Add booking_token to response data for debugging
        $session_data['booking_token'] = $booking_token;

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Booking session created.', 'yatra'),
            'data' => $session_data,
            'redirect_url' => $redirect_url,
        ]);
    }

    /**
     * Get booking session data
     */
    public function get_session(WP_REST_Request $request): WP_REST_Response
    {
        $session_data = yatra_get_booking_session();

        // Recover from transient when PHPSESSID didn't propagate to REST.
        // The JS appends `?booking_token=…` to the GET URL specifically so
        // this branch can rehydrate after a page refresh — without it the
        // sidebar's applied-coupon UI would never re-show and the remove
        // button stayed hidden.
        if (empty($session_data) || empty($session_data['trip_id'])) {
            $token_raw = $request->get_param('booking_token');
            if (empty($token_raw) && isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
                $token_raw = wp_unslash((string) $_GET['booking_token']);
            }
            if (!empty($token_raw) && is_string($token_raw)) {
                $token = sanitize_text_field($token_raw);
                $transient_data = get_transient($token);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $session_data = $transient_data;
                    $_SESSION['yatra_booking'] = $session_data;
                    $_SESSION['yatra_booking_token'] = $token;
                }
            }
        }

        if (empty($session_data) || empty($session_data['trip_id'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('No active booking session.', 'yatra'),
                'data' => null,
            ]);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $session_data,
        ]);
    }

    /**
     * Clear booking session
     */
    public function clear_session(WP_REST_Request $request): WP_REST_Response
    {
        // M-2: restore CSRF protection stripped by public_permission_callback.
        if (($blocked = $this->guardPublicBookingMutation($request)) !== null) {
            return $blocked;
        }

        yatra_clear_booking_session();

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Booking session cleared.', 'yatra'),
        ]);
    }

    /**
     * Get trip data for booking page
     */
    public function get_trip_for_booking(WP_REST_Request $request): WP_REST_Response
    {
        $trip_id = (int) $request->get_param('id');

        $trip = $this->tripRepository->findPublished($trip_id);

        if (!$trip) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Trip not found.', 'yatra'),
            ], 404);
        }

        // Format trip data for booking
        $trip_data = [
            'id' => (int) $trip->id,
            'title' => $trip->title,
            'slug' => $trip->slug,
            'featured_image' => $trip->featured_image,
            'duration_days' => (int) $trip->duration_days,
            'duration_nights' => (int) $trip->duration_nights,
            // Hour-based day tours (0 on every day-based trip). Additive field:
            // existing consumers keep reading duration_days/duration_nights.
            'duration_hours' => (int) ($trip->duration_hours ?? 0),
            'difficulty_level' => $trip->difficulty_level,
            'min_travelers' => (int) ($trip->min_travelers ?: 1),
            'max_travelers' => (int) ($trip->max_travelers ?: 20),
            'original_price' => (float) $trip->original_price,
            'sale_price' => (float) $trip->sale_price,
            'price' => !empty($trip->discounted_price) ? (float) $trip->discounted_price : (float) $trip->original_price,
            'currency' => \Yatra\Services\SettingsService::getCurrency(),
            'starting_location' => $trip->starting_location,
            'ending_location' => $trip->ending_location,
        ];

        return new WP_REST_Response([
            'success' => true,
            'data' => $trip_data,
        ]);
    }

    /**
     * Create a new booking OR process remaining payment (same REST route).
     *
     * Regular checkout: persists the booking first (BookingService::createBooking), then starts
     * online payment if needed; payment rows are written when the gateway confirms success
     * (confirm endpoint, webhooks, IPN, or recordGatewayPayment for immediate captures).
     *
     * Remaining / balance payment: does not create a booking — only charges the existing row
     * and records a payment on success via the same gateway completion paths.
     */
    /**
     * Validate the booking-scoped CSRF nonce.
     *
     * Looks first in the `X-Yatra-Booking-Nonce` request header
     * (the JS frontend's path), then in JSON body keys used by
     * older or non-JS fallback flows. Returns true on a valid
     * nonce, false otherwise.
     *
     * @param WP_REST_Request          $request
     * @param array<string, mixed>|null $data    decoded JSON body
     */
    private function verifyBookingNonce(WP_REST_Request $request, $data): bool
    {
        $nonce = (string) $request->get_header('X-Yatra-Booking-Nonce');
        if ($nonce === '' && \is_array($data)) {
            $nonce = (string) (
                $data['_yatra_booking_nonce']
                ?? $data['yatra_booking_nonce']
                ?? $data['booking_nonce']
                ?? ''
            );
        }
        if ($nonce === '') {
            return false;
        }
        return (bool) wp_verify_nonce($nonce, 'yatra_booking_action');
    }

    /**
     * CSRF guard for the public booking-session mutations (M-2).
     *
     * `public_permission_callback` strips WP's REST cookie-nonce so guests can
     * reach these routes, which would otherwise leave them open to cross-site
     * forgery of a visitor's session. This restores protection by requiring at
     * least one signal that an honest same-origin checkout always carries:
     *   - the booking-scoped nonce (`X-Yatra-Booking-Nonce`), or
     *   - a valid WP REST nonce (`X-WP-Nonce`, the one that was stripped), or
     *   - a booking_token transient, or
     *   - an active PHP booking session.
     * A blind cross-site POST has none of these.
     *
     * Monitor-first: returns a 403 response ONLY when the guard is enforcing;
     * in monitor mode it logs and returns null so behaviour is unchanged.
     *
     * @param array<string, mixed>|null $data decoded JSON body (decoded here if null)
     * @return WP_REST_Response|null 403 response to short-circuit with, or null to proceed
     */
    private function guardPublicBookingMutation(WP_REST_Request $request, $data = null): ?WP_REST_Response
    {
        if ($data === null) {
            $data = $request->get_json_params();
        }

        // 1) booking-scoped nonce, or 2) the stripped WP REST nonce.
        if ($this->verifyBookingNonce($request, $data)) {
            return null;
        }
        $restNonce = (string) $request->get_header('X-WP-Nonce');
        if ($restNonce !== '' && wp_verify_nonce($restNonce, 'wp_rest')) {
            return null;
        }

        // 3) a booking-session token (body first, then ?booking_token=).
        $token = '';
        if (is_array($data) && !empty($data['booking_token']) && is_string($data['booking_token'])) {
            $token = sanitize_text_field((string) $data['booking_token']);
        } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
            $token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
        }
        if ($token !== '' && is_array(get_transient($token))) {
            return null;
        }

        // 4) an active server-side booking session.
        if (function_exists('yatra_get_booking_session')) {
            $session = yatra_get_booking_session();
            if (!empty($session) && !empty($session['trip_id'])) {
                return null;
            }
        }

        if (\Yatra\Security\Guard::denied('public_booking_csrf', [
            'route' => $request->get_route(),
        ])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Your session could not be verified. Please refresh the page and try again.', 'yatra'),
            ], 403);
        }

        return null;
    }

    /**
     * IDs of enabled email-type fields in a single form section.
     *
     * "Email type" follows the same rule as the admin form-builder's
     * "form captures email" notice: a field with type === 'email' OR the
     * conventional id === 'email'. Used so the booking email can be resolved
     * from a CUSTOM email field (e.g. id 'work_email') and not only the locked
     * core `email` field. On a default/un-customised form this returns
     * ['email'] for the contact section and [] for the traveler section, so
     * the downstream resolution collapses to the original behaviour.
     *
     * @param array<string,mixed> $section
     * @return array<int,string>
     */
    private function emailFieldIds(array $section): array
    {
        if (empty($section['fields']) || !is_array($section['fields'])) {
            return [];
        }
        $ids = [];
        foreach ($section['fields'] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $enabled  = !isset($field['enabled']) || (bool) $field['enabled'];
            $is_email = (($field['type'] ?? '') === 'email') || (($field['id'] ?? '') === 'email');
            if ($enabled && $is_email && !empty($field['id'])) {
                $ids[] = (string) $field['id'];
            }
        }
        return $ids;
    }

    /**
     * Enforce required booking-form fields server-side (Dynamic Form module).
     *
     * Mirrors the frontend's required rules so a crafted request can't omit a
     * required field (built-in or CUSTOM). Only enabled+required fields in
     * enabled sections are checked, honouring the operator's saved config.
     * `email` and contact `phone` are skipped — they have dedicated handling
     * (email resolution + the contact-phone check). Returns an error message,
     * or null when everything required is present.
     *
     * @param array<string,mixed>      $form_config
     * @param array<string,mixed>      $data
     * @param array<int,mixed>         $travelers
     */
    private function validateRequiredFormFields(
        array $form_config,
        array $data,
        array $travelers,
        bool $contact_enabled,
        bool $traveler_enabled
    ): ?string {
        $is_missing = static function ($value): bool {
            return !is_scalar($value) || trim((string) $value) === '';
        };

        // --- Contact section (flat contact_<id> keys) ---
        if ($contact_enabled && !empty($form_config['contact_form']['fields']) && is_array($form_config['contact_form']['fields'])) {
            foreach ($form_config['contact_form']['fields'] as $field) {
                if (!is_array($field) || empty($field['enabled']) || empty($field['required']) || empty($field['id']) || ($field['type'] ?? '') === 'text_block') {
                    continue;
                }
                $id = (string) $field['id'];
                if ($id === 'email' || $id === 'phone') {
                    continue; // handled by the email resolution + contact-phone check
                }
                if ($is_missing($data['contact_' . $id] ?? null)) {
                    /* translators: %s: form field label. */
                    return sprintf(__('%s is required.', 'yatra'), (string) ($field['label'] ?? $id));
                }
            }
        }

        // --- Emergency section (flat emergency_<id> keys) ---
        $emergency = $form_config['emergency_contact_form'] ?? null;
        $emergency_enabled = is_array($emergency) && (!isset($emergency['enabled']) || (bool) $emergency['enabled']);
        if ($emergency_enabled && !empty($emergency['fields']) && is_array($emergency['fields'])) {
            foreach ($emergency['fields'] as $field) {
                if (!is_array($field) || empty($field['enabled']) || empty($field['required']) || empty($field['id']) || ($field['type'] ?? '') === 'text_block') {
                    continue;
                }
                $id = (string) $field['id'];
                if ($is_missing($data['emergency_' . $id] ?? null)) {
                    /* translators: %s: emergency contact field label. */
                    return sprintf(__('Emergency contact: %s is required.', 'yatra'), (string) ($field['label'] ?? $id));
                }
            }
        }

        // --- Traveler section (per-traveler travelers[i][<id>]) ---
        // Skipped when the section is off (book-by-count synthesises travelers).
        if ($traveler_enabled && !empty($form_config['traveler_form']['fields']) && is_array($form_config['traveler_form']['fields'])) {
            $required_traveler_fields = [];
            foreach ($form_config['traveler_form']['fields'] as $field) {
                if (is_array($field) && !empty($field['enabled']) && !empty($field['required']) && !empty($field['id']) && ($field['type'] ?? '') !== 'text_block') {
                    $required_traveler_fields[(string) $field['id']] = [
                        'label'      => (string) ($field['label'] ?? $field['id']),
                        // "lead" fields are only required on the lead traveler;
                        // absent/"all" is required on every traveler (legacy).
                        'applies_to' => ($field['applies_to'] ?? 'all'),
                    ];
                }
            }
            if (!empty($required_traveler_fields)) {
                $traveler_index = 0;
                foreach ($travelers as $traveler) {
                    if (!is_array($traveler)) {
                        continue;
                    }
                    // Only real travelers; skip any contact/emergency pseudo-entries.
                    if (isset($traveler['type']) && $traveler['type'] !== 'traveler') {
                        continue;
                    }
                    $traveler_index++;
                    foreach ($required_traveler_fields as $fid => $meta) {
                        // Lead-only required fields apply to Traveler 1 only.
                        if (($meta['applies_to'] ?? 'all') === 'lead' && $traveler_index !== 1) {
                            continue;
                        }
                        if ($is_missing($traveler[$fid] ?? null)) {
                            /* translators: 1: traveler number, 2: field label. */
                            return sprintf(__('Traveler %1$d: %2$s is required.', 'yatra'), $traveler_index, $meta['label']);
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Refuse a customer booking below the trip's minimum travelers.
     *
     * @param object $trip  Trip row.
     * @param int    $count Travelers in the booking.
     * @return string|null Error message when below the minimum, otherwise null.
     */
    private function validateMinTravelers($trip, int $count): ?string
    {
        $min = SingleTripController::getEffectiveMinTravelers($trip);
        if ($count >= $min) {
            return null;
        }

        return sprintf(
            /* translators: %d: minimum number of travelers for one booking. */
            _n('This trip needs at least %d traveler per booking.', 'This trip needs at least %d travelers per booking.', $min, 'yatra'),
            $min
        );
    }

    /**
     * Enforce per-group category size limits at booking time.
     *
     * A traveler category priced "per group" (pricing_mode === 'per_group')
     * charges one flat price for the whole group, bounded by an optional group
     * size range (min_pax / max_pax) configured on the category. This validates
     * the selected headcount for each such category against that range.
     *
     * It is a strict no-op for per-person categories and for per-group
     * categories that have no limit configured, so existing trips are
     * unaffected. Categories that aren't selected (count 0) are skipped.
     *
     * @param array<int, mixed>        $price_types     Resolved price types (carry pricing_mode/min_pax/max_pax).
     * @param array<int|string, mixed> $traveler_counts Selected count keyed by category id.
     * @return string|null Error message when a limit is violated, otherwise null.
     */
    private function validateGroupSizeLimits(array $price_types, array $traveler_counts): ?string
    {
        foreach ($price_types as $pt) {
            $pt = (array) $pt;

            if (($pt['pricing_mode'] ?? 'per_person') !== 'per_group') {
                continue;
            }

            $cid = $pt['category_id'] ?? null;
            if ($cid === null) {
                continue;
            }

            // traveler_counts may be keyed by int or string category id.
            $count = (int) ($traveler_counts[(int) $cid]
                ?? $traveler_counts[(string) $cid]
                ?? 0);
            if ($count <= 0) {
                continue; // category not selected — nothing to validate
            }

            $label    = $pt['category_label'] ?? ($pt['label'] ?? __('group', 'yatra'));
            $min      = (isset($pt['min_pax']) && $pt['min_pax'] !== null && $pt['min_pax'] !== '') ? (int) $pt['min_pax'] : null;
            $max      = (isset($pt['max_pax']) && $pt['max_pax'] !== null && $pt['max_pax'] !== '') ? (int) $pt['max_pax'] : null;
            $overflow = ($pt['group_overflow'] ?? 'block') === 'per_block' ? 'per_block' : 'block';

            if ($min !== null && $min > 0 && $count < $min) {
                /* translators: 1: category label, 2: minimum group size. */
                return sprintf(__('%1$s requires at least %2$d people.', 'yatra'), $label, $min);
            }
            // In "per_block" mode a party may exceed the max group size — it just
            // buys additional group blocks — so only enforce the max for "block".
            if ($overflow !== 'per_block' && $max !== null && $max > 0 && $count > $max) {
                /* translators: 1: category label, 2: maximum group size. */
                return sprintf(__('%1$s allows a maximum of %2$d people.', 'yatra'), $label, $max);
            }
        }

        return null;
    }

    public function create_booking(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $data = $request->get_json_params();

        // reCAPTCHA v3 — no-op unless the booking form is explicitly protected in
        // settings (off by default so payment flows are never gated unless the
        // operator opts in).
        $isLinkedBooking = self::$linkedCheckout !== null;
        // A linked booking belongs to a checkout whose request already passed
        // reCAPTCHA (a token can only be verified once).
        $recaptcha = $isLinkedBooking ? ['success' => true] : \Yatra\Services\RecaptchaService::verifyForm(
            'booking',
            (string) (($data['recaptcha_token'] ?? '') ?: ''),
            $_SERVER['REMOTE_ADDR'] ?? null
        );
        if (empty($recaptcha['success'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $recaptcha['message'] ?? __('reCAPTCHA verification failed.', 'yatra'),
            ], 400);
        }

        // ========================================
        // CSRF — booking-scoped action nonce
        // ========================================
        // The public_permission_callback on this route intentionally
        // bypasses WP's default cookie/nonce check so guests can hit it
        // at all. That bypass would otherwise leave the endpoint open
        // to cross-site forgery (any third-party page could POST a
        // booking using the visitor's session).
        //
        // We validate a booking-scoped action nonce here instead. The
        // token is minted at page-render time (FrontendAssetsProvider
        // injects it into `yatraBookingData.bookingNonce`) and the JS
        // forwards it in `X-Yatra-Booking-Nonce`. We also accept it in
        // the JSON body for any non-JS fallback flow.
        //
        // Returns 403 on failure — distinct from the 401 used by the
        // login/guest-checkout gates so frontends can distinguish
        // "security check failed" from "auth required".
        if (!$this->verifyBookingNonce($request, $data)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Security check failed. Please refresh the page and try again.', 'yatra'),
                'code' => 'invalid_nonce',
            ], 403);
        }

        // ========================================
        // REMAINING PAYMENT vs NEW BOOKING
        // ========================================
        // A leftover PHP session from "pay remaining balance" must not hijack a normal
        // checkout POST (full traveler payload). Only treat as remaining-payment when the
        // client is actually on that flow (hidden field) or sends no new-booking travelers.
        // Early return: process_remaining_payment() — no createBooking().
        if (yatra_has_remaining_session()) {
            $is_remaining_checkout = !empty($data['is_remaining_payment']);
            $travelers_payload = $data['travelers'] ?? null;
            $has_new_booking_travelers = is_array($travelers_payload) && count($travelers_payload) > 0;

            if ($is_remaining_checkout) {
                return $this->process_remaining_payment($request);
            }

            if ($has_new_booking_travelers) {
                yatra_clear_remaining_session();
            } else {
                return $this->process_remaining_payment($request);
            }
        }

        // ========================================
        // NEW BOOKING CHECKOUT (not pay-remaining)
        // ========================================
        // Below: createBooking() runs once; payment is initiated afterward if amount_due > 0.

        // ========================================
        // GET BOOKING SETTINGS
        // ========================================
        $settings = [
            'booking_confirmation' => \Yatra\Services\SettingsService::get('booking_confirmation', true),
            'auto_confirm_mode' => \yatra_get_auto_confirm_mode(),
            'require_login' => \Yatra\Services\SettingsService::get('require_login', false),
            'allow_guest_checkout' => \Yatra\Services\SettingsService::get('allow_guest_checkout', true),
            'booking_expiry_hours' => (int) \Yatra\Services\SettingsService::get('booking_expiry_hours', 24),
            'auto_confirm_pay_later' => \Yatra\Services\SettingsService::get('auto_confirm_pay_later', true),
        ];

        // ========================================
        // CHECK LOGIN REQUIREMENT
        // ========================================
        if ($settings['require_login'] && !is_user_logged_in()) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('You must be logged in to make a booking.', 'yatra'),
                'code' => 'login_required',
                'login_url' => wp_login_url(home_url($_SERVER['REQUEST_URI'] ?? '')),
            ], 401);
        }

        // Check guest checkout
        if (!$settings['allow_guest_checkout'] && !is_user_logged_in()) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Guest checkout is not allowed. Please log in or create an account.', 'yatra'),
                'code' => 'guest_not_allowed',
                'login_url' => wp_login_url(home_url($_SERVER['REQUEST_URI'] ?? '')),
            ], 401);
        }

        // ========================================
        // GUEST EMAIL VERIFICATION GATE
        // ========================================
        // When `require_guest_email_verification` is on AND the
        // customer is not logged in, the booking goes through a
        // two-step flow:
        //   1. Booking row is created with status='pending_verification'
        //      so the operator sees the intent in the admin and the
        //      cron can purge unverified rows after N days.
        //   2. A magic-link email is sent. Payment is NOT initiated
        //      until the customer clicks the link.
        //   3. On click, /yatra/v1/booking/verify-email validates the
        //      HMAC token, flips status to 'pending', and redirects
        //      to the payment continuation URL.
        // Logged-in users skip this entirely — their email is already
        // verified by WordPress on registration.
        $needs_email_verification = !is_user_logged_in()
            && (bool) \Yatra\Services\SettingsService::get('require_guest_email_verification', false);
        /**
         * Whether this checkout must verify the contact email first. Pro's
         * Travel Agency module skips it for an agency that proved itself with
         * its agency code (the contact email is the guest's, not the booker's).
         *
         * @since 3.2.0
         */
        $needs_email_verification = (bool) apply_filters('yatra_checkout_requires_email_verification', $needs_email_verification, $data);

        // Get session data (a linked booking brings its own).
        $session = $isLinkedBooking ? self::$linkedCheckout['session'] : yatra_get_booking_session();

        // REST requests don't always carry PHPSESSID in the same scope as the
        // page that rendered the booking form (cookie path mismatches, output
        // buffering before session_start, server-side caching, etc). When
        // `$session` is empty we try to rehydrate from the transient backup that
        // BookingPageHandler writes when the form is rendered — the JS submit
        // now carries `booking_token` in the request body for exactly this
        // recovery path. Without this, `traveler_counts` / `pricing_type` /
        // `price_types` are lost and a `traveler_based` trip's
        // calculatePricing() collapses to 0, then BookingService rejects with
        // "Total amount must be greater than zero."
        if ((empty($session) || empty($session['trip_id'])) && !empty($data['booking_token'])) {
            $tokenFromBody = sanitize_text_field((string) $data['booking_token']);
            if ($tokenFromBody !== '') {
                $transient_data = get_transient($tokenFromBody);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $session = $transient_data;
                }
            }
        }

        // Validate we have session data or direct booking data
        $trip_id = !empty($data['trip_id']) ? (int) $data['trip_id'] : ($session['trip_id'] ?? 0);
        
        if (!$trip_id) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('No trip selected for booking.', 'yatra'),
            ], 400);
        }

        // Which booking-form sections are enabled (Pro Dynamic Form module).
        // The default config has every section enabled, so on existing/un-customised
        // sites $contact_enabled and $traveler_enabled are both true and the logic
        // below behaves exactly as before — only disabled sections change anything.
        // Scoped to the trip being booked — the same config the checkout
        // rendered, so a field hidden for this trip is never treated as required.
        $form_config      = function_exists('yatra_get_booking_form_config')
            ? yatra_get_booking_form_config($trip_id > 0 ? (int) $trip_id : null)
            : [];
        $contact_enabled  = !isset($form_config['contact_form']['enabled']) || (bool) $form_config['contact_form']['enabled'];
        $traveler_enabled = !isset($form_config['traveler_form']['enabled']) || (bool) $form_config['traveler_form']['enabled'];

        // Get contact email - handle both flat and nested formats
        $contact_email = trim((string) ($data['contact_email'] ?? ''));
        $contact_phone = $data['contact_phone'] ?? '';
        // International phone widget: fold the chosen country (companion
        // *_country field carrying the ISO) into the number as "+<dial><digits>".
        // A no-op for legacy submissions with no companion field, an already
        // "+"-prefixed value, or an unknown ISO — so existing data is never
        // altered and nothing is invented.
        $contact_phone = \Yatra\Helpers\FormatHelper::combineInternationalPhone(
            (string) $contact_phone,
            (string) ($data['contact_phone_country'] ?? '')
        );
        $contact_first_name = $data['contact_first_name'] ?? '';
        $contact_last_name = $data['contact_last_name'] ?? '';
        $contact_country = $data['contact_country'] ?? '';

        $contact_nationality = $data['contact_nationality'] ?? '';
        $contact_address = $data['contact_address'] ?? '';

        // Emergency contact
        $emergency_name = $data['emergency_name'] ?? '';
        $emergency_phone = \Yatra\Helpers\FormatHelper::combineInternationalPhone(
            (string) ($data['emergency_phone'] ?? ''),
            (string) ($data['emergency_phone_country'] ?? '')
        );
        $emergency_relationship = $data['emergency_relationship'] ?? '';

        // Travel details
        $travel_date = $data['travel_date'] ?? ($session['travel_date'] ?? '');
        $travelers = $data['travelers'] ?? [];

        // EMAIL RESOLUTION: prefer the Contact email. When it's missing — the
        // Contact section is off, or the operator collects email through a
        // CUSTOM email-type field rather than the locked core `email` field —
        // resolve it from the form config instead, mirroring the admin
        // "form captures email" notice (contact + traveler sections). At least
        // one enabled form must capture an email; the form builder warns the
        // operator about this too. On a default form the core `email` field
        // already populated $contact_email, so none of the fallbacks run.

        // (a) Custom email-type field in the Contact section (submitted as
        // contact_<id>). The core `email` field is already read above, so skip
        // it here.
        if ($contact_email === '' && $contact_enabled) {
            foreach ($this->emailFieldIds($form_config['contact_form'] ?? []) as $fid) {
                if ($fid === 'email') {
                    continue;
                }
                $val = trim((string) ($data['contact_' . $fid] ?? ''));
                if ($val !== '' && is_email($val)) {
                    $contact_email = $val;
                    break;
                }
            }
        }

        // (b) Fall back to a traveler email — the conventional `email` key OR
        // any traveler email-type field — adopting the lead traveler's
        // name/phone as the contact when the Contact section is off, so the
        // booking/customer isn't nameless. On a default form this checks only
        // $t['email'], identical to the original behaviour.
        if ($contact_email === '' && is_array($travelers)) {
            $traveler_email_ids = $traveler_enabled
                ? $this->emailFieldIds($form_config['traveler_form'] ?? [])
                : [];
            if (!in_array('email', $traveler_email_ids, true)) {
                $traveler_email_ids[] = 'email';
            }
            foreach ($travelers as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $found = '';
                foreach ($traveler_email_ids as $fid) {
                    if (!empty($t[$fid]) && is_email((string) $t[$fid])) {
                        $found = trim((string) $t[$fid]);
                        break;
                    }
                }
                if ($found !== '') {
                    $contact_email = $found;
                    if ($contact_first_name === '') { $contact_first_name = (string) ($t['first_name'] ?? ''); }
                    if ($contact_last_name === '')  { $contact_last_name  = (string) ($t['last_name'] ?? ''); }
                    if (empty($contact_phone) && !empty($t['phone'])) { $contact_phone = (string) $t['phone']; }
                    break;
                }
            }
        }

        // When the Traveler form is disabled there are no per-traveler fields, so
        // build traveler rows from the selected count and use the lead contact as
        // traveler 1 (book-by-count). Only runs when the section is off.
        if (!$traveler_enabled && (empty($travelers) || !is_array($travelers))) {
            $synth_count = (int) ($data['travelers_count']
                ?? $session['travelers']
                ?? (is_array($session['traveler_counts'] ?? null) ? array_sum(array_map('intval', $session['traveler_counts'])) : 0));
            $synth_count = max(1, $synth_count);
            $travelers = [];
            for ($i = 1; $i <= $synth_count; $i++) {
                $travelers[] = [
                    'type'       => 'traveler',
                    'first_name' => $i === 1 ? $contact_first_name : '',
                    'last_name'  => $i === 1 ? $contact_last_name : '',
                    'email'      => $i === 1 ? $contact_email : '',
                ];
            }
        }

        // Validate required fields — email is always required (resolved above).
        if ($contact_email === '' || !is_email($contact_email)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('A valid email address is required to complete this booking.', 'yatra'),
            ], 400);
        }

        // Phone belongs to the Contact section. Require it only when that section
        // is enabled AND the phone field is itself enabled+required in the config,
        // so an operator who made phone optional (or disabled it) via the Dynamic
        // Form module isn't blocked on a field the customer never saw. On a
        // default form phone is locked+required, so this is unchanged for
        // existing Free/Pro users.
        $contact_phone_required = false;
        if ($contact_enabled && !empty($form_config['contact_form']['fields']) && is_array($form_config['contact_form']['fields'])) {
            foreach ($form_config['contact_form']['fields'] as $cf) {
                if (is_array($cf) && ($cf['id'] ?? '') === 'phone') {
                    $cf_enabled = !isset($cf['enabled']) || (bool) $cf['enabled'];
                    $contact_phone_required = $cf_enabled && !empty($cf['required']);
                    break;
                }
            }
        } elseif ($contact_enabled) {
            // No field metadata available (legacy/edge): preserve the original
            // "require phone when contact is on" behaviour.
            $contact_phone_required = true;
        }
        if ($contact_phone_required && empty($contact_phone)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Phone number is required.', 'yatra'),
            ], 400);
        }

        if (empty($travel_date)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Travel date is required.', 'yatra'),
            ], 400);
        }

        if (empty($travelers) || !is_array($travelers)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('At least one traveler is required.', 'yatra'),
            ], 400);
        }

        // Server-side enforcement of required form fields (incl. CUSTOM fields).
        // Gated on the Dynamic Form Field module: free/default installs keep their
        // existing validation untouched. Mirrors the frontend's required rules so
        // a crafted request can't bypass them; respects the operator's config
        // (only enabled+required fields in enabled sections are checked).
        // A linked booking reuses the travellers checked on the first booking;
        // the extra places it needs are completed later from My Account.
        if (!$isLinkedBooking && function_exists('apply_filters') && apply_filters('yatra_dynamic_form_field_enabled', false)) {
            $required_error = $this->validateRequiredFormFields(
                is_array($form_config) ? $form_config : [],
                $data,
                $travelers,
                $contact_enabled,
                $traveler_enabled
            );
            if ($required_error !== null) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $required_error,
                ], 400);
            }
        }

        // Get trip data
        $trip = $this->tripRepository->findPublished($trip_id);

        if (!$trip) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Trip not found.', 'yatra'),
            ], 404);
        }

        // Booked elsewhere / enquiry-only: no Yatra checkout (3.3).
        if (!$isLinkedBooking && function_exists('yatra_trip_booking_closed_reason') && yatra_trip_booking_closed_reason($trip) !== '') {
            return new WP_REST_Response([
                'success' => false,
                'code' => 'booking_closed',
                'message' => __('This trip can\'t be booked here. Please see the trip page.', 'yatra'),
            ], 400);
        }

        // ========================================
        // PRICING via CalculationService (single source of truth)
        // ========================================
        // Count only actual travelers (exclude contact and emergency contact)
        $travelers_count = 0;
        foreach ($travelers as $traveler) {
            if (isset($traveler['type']) && $traveler['type'] === 'traveler') {
                $travelers_count++;
            }
        }
        // Fallback if no type is set (legacy data)
        if ($travelers_count === 0) {
            $travelers_count = count($travelers);
        }
        
        $payment_method = strtolower(trim(sanitize_text_field($data['payment_method'] ?? ($session['payment_method'] ?? 'full'))));
        if ($payment_method === '') {
            $payment_method = 'full';
        }
        $payment_gateway = strtolower(trim(sanitize_text_field($data['payment_gateway'] ?? '')));

        // An absent or unknown gateway used to fall through to 'pay_later',
        // which is an OFFLINE gateway — so a checkout that posted no payment
        // method at all was quietly booked as "pay on arrival": no card, no
        // charge, a confirmed-looking booking and a confirmation email. A card
        // field left empty is the usual way to reach this, which is exactly how
        // it was reported. Fall back to pay_later only where the operator
        // actually offers it, and otherwise ask for a payment method rather
        // than inventing one.
        $gatewayError = null;

        try {
            $enabledGateways = \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance()->getEnabledGateways();
        } catch (\Throwable $e) {
            // Registry unavailable: keep the long-standing behaviour rather than
            // blocking checkout on a diagnostic we cannot run.
            $enabledGateways = [];
        }

        if ($enabledGateways !== []) {
            if ($payment_gateway === '') {
                $payment_gateway = isset($enabledGateways['pay_later']) ? 'pay_later' : '';
                if ($payment_gateway === '') {
                    $gatewayError = __('Please choose how you would like to pay.', 'yatra');
                }
            } elseif (!isset($enabledGateways[$payment_gateway])) {
                $gatewayError = __('That payment method is not available. Please choose another.', 'yatra');
            }
        } elseif ($payment_gateway === '') {
            $payment_gateway = 'pay_later';
        }

        if ($gatewayError !== null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $gatewayError,
                'code' => 'invalid_payment_gateway',
            ], 400);
        }

        // Get coupon code from request OR session
        $coupon_code = sanitize_text_field($data['coupon_code'] ?? '');
        if (empty($coupon_code) && !empty($session['coupon']['code'])) {
            $coupon_code = sanitize_text_field($session['coupon']['code']);
        }
        
        $departure_time = $data['departure_time'] ?? ($session['departure_time'] ?? '');
        $additional_services = $data['additional_services'] ?? ($session['additional_services'] ?? []);
        $availability_id = $data['availability_id'] ?? ($session['availability_id'] ?? null);
        
        // Build traveler_counts from travelers array or session
        $traveler_counts = [];
        if (!empty($data['traveler_counts']) && is_array($data['traveler_counts'])) {
            $traveler_counts = $data['traveler_counts'];
        } elseif (!empty($session['traveler_counts']) && is_array($session['traveler_counts'])) {
            $traveler_counts = $session['traveler_counts'];
        } else {
            // Build from travelers array if category_id is present
            foreach ($travelers as $traveler) {
                $categoryId = $traveler['category_id'] ?? null;
                if ($categoryId) {
                    if (!isset($traveler_counts[$categoryId])) {
                        $traveler_counts[$categoryId] = 0;
                    }
                    $traveler_counts[$categoryId]++;
                }
            }
            if (empty($traveler_counts) && $travelers_count > 0) {
                $traveler_counts['default'] = $travelers_count;
            }
        }
        
        // Pricing single source of truth: ALWAYS use calculateFromSession.
        //
        // The booking session is kept in sync by the JS layer — every
        // service toggle, traveler-count change, and coupon apply/remove
        // POSTs to /booking/session, which updates the transient. The
        // sidebar's `/booking/summary` then renders from
        // `calculateFromSession($session, …)`. If we built a second pricing
        // path here from form fields, any subtle drift (form missing a
        // category_id, traveler_counts aggregated as 'default', etc) would
        // produce a different total than the customer saw — they'd be
        // charged something they didn't agree to. So we merge the latest
        // session with any form-submitted overrides (services list,
        // travel_date, availability_id) and let calculateFromSession do
        // the math the same way the sidebar did.
        $calculationService = new CalculationService();
        $session_for_pricing = is_array($session) ? $session : [];
        $session_for_pricing['trip_id'] = $trip_id;
        $session_for_pricing['travelers'] = $travelers_count;
        // Prefer per-category counts when we have them — otherwise let
        // calculateFromSession fall back to its internal handling.
        if (!empty($traveler_counts) && is_array($traveler_counts)) {
            $session_for_pricing['traveler_counts'] = $traveler_counts;
        }
        if (!empty($travel_date)) {
            $session_for_pricing['travel_date'] = $travel_date;
        }
        if (!empty($departure_time)) {
            $session_for_pricing['departure_time'] = $departure_time;
        }
        if (!empty($availability_id) && is_numeric($availability_id)) {
            $session_for_pricing['availability_id'] = (int) $availability_id;
        }
        if (is_array($additional_services)) {
            $session_for_pricing['additional_services'] = array_values(array_map('intval', $additional_services));
        }

        // Accommodation option + travel insurance answer (3.3). The checkout
        // form posts both, so a card retry (whose session is gone) is priced
        // the same; a linked cart booking keeps its own session's choices.
        if (!$isLinkedBooking) {
            if (isset($data['accommodation']) && is_scalar($data['accommodation'])) {
                $session_for_pricing['accommodation'] = sanitize_key((string) $data['accommodation']);
            }
            if (array_key_exists('travel_insurance', (array) $data)) {
                $session_for_pricing['travel_insurance'] = \Yatra\Services\CheckoutChoiceService::insuranceAnswer(
                    is_scalar($data['travel_insurance']) || is_bool($data['travel_insurance']) ? $data['travel_insurance'] : null
                );
            }
            $choiceError = \Yatra\Services\CheckoutChoiceService::validateAccommodation((int) $trip_id, (string) ($session_for_pricing['accommodation'] ?? ''));
            $choiceField = 'accommodation';
            if ($choiceError === '' && empty($session_for_pricing['is_remaining_payment'])) {
                $choiceError = \Yatra\Services\CheckoutChoiceService::validateInsurance(
                    (int) $trip_id,
                    \Yatra\Services\CheckoutChoiceService::insuranceAnswer($session_for_pricing['travel_insurance'] ?? null)
                );
                $choiceField = 'travel_insurance';
            }
            if ($choiceError !== '') {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $choiceError,
                    'code' => $choiceField,
                    'errors' => [$choiceField => [$choiceError]],
                ], 400);
            }
        }

        try {
            $pricing = $calculationService->calculateFromSession(
                $session_for_pricing,
                $coupon_code,
                $payment_method
            );
        } catch (\Throwable $e) {
            $pricing = [];
        }

        // If the session is so degenerate that even calculateFromSession
        // couldn't make a positive total (e.g. no traveler_counts at all),
        // surface that cleanly so the booking is rejected with a friendly
        // error rather than silently charging $0.
        if (((float) ($pricing['final_total'] ?? 0)) <= 0) {
            try {
                $sessionPricing = $calculationService->calculatePricing([
                    'trip_id'           => $trip_id,
                    'travelers_count'   => $travelers_count,
                    'traveler_counts'   => $traveler_counts,
                    'travel_date'       => $travel_date,
                    'departure_time'    => $departure_time,
                    'selected_services' => $additional_services,
                    'availability_id'   => (!empty($availability_id) && is_numeric($availability_id)) ? (int) $availability_id : null,
                    'coupon_code'       => $coupon_code,
                    'payment_method'    => $payment_method,
                ]);
                if (((float) ($sessionPricing['final_total'] ?? 0)) > 0) {
                    $pricing = $sessionPricing;
                }
            } catch (\Throwable $e) {
                // Keep $pricing as-is; downstream guard will surface a clean error.
            }
        }

        // Enforce per-group category size limits (min_pax / max_pax). A per-group
        // category charges one flat price for a group within the configured
        // range, so a selection outside that range must be rejected before we
        // charge. No-op for per-person categories and categories with no limits.
        $group_size_error = $this->validateGroupSizeLimits($pricing['price_types'] ?? [], $traveler_counts);
        if ($group_size_error !== null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $group_size_error,
            ], 400);
        }

        // The trip's minimum, checked here too because the session can be edited
        // or skipped after it was created. Staff bookings don't come through here.
        $min_travelers_error = $this->validateMinTravelers(
            $trip,
            !empty($traveler_counts) ? (int) array_sum(array_map('intval', $traveler_counts)) : $travelers_count
        );
        if ($min_travelers_error !== null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $min_travelers_error,
            ], 400);
        }

        // Extract pricing results
        $total_amount           = $pricing['final_total'];
        $amount_due             = $pricing['amount_due'];
        $amount_paid            = $pricing['amount_paid'];
        $tax_calculation        = $pricing['tax_calculation'];
        $tax_breakdown          = $tax_calculation['tax_breakdown'];
        $total_tax_amount       = $tax_calculation['total_tax_amount'];
        
                $tax_inclusive           = $tax_calculation['tax_inclusive'];
        $tax_rate               = $tax_calculation['tax_rate'];
        $subtotal_before_discount = $pricing['subtotal'];
        $discount_amount        = $pricing['total_discount_amount'];
        // The customer's coupon wins when both apply: coupon usage limits (total and
        // per customer) count bookings by this code, so storing the automatic group
        // discount's code instead let a single-use coupon be used again and again.
        $couponApplied          = !empty($pricing['coupon_discount']['code'])
            && (float) ($pricing['coupon_discount']['calculated_amount'] ?? ($pricing['coupon_discount']['amount'] ?? 1)) > 0;
        $discount_code          = $couponApplied
            ? $pricing['coupon_discount']['code']
            : ($pricing['group_discount']['code'] ?? null);

        // ========================================
        // CAPACITY / WAITLIST
        // ========================================
        $resolvedAvailabilityForWaitlist = null;
        if ($travel_date !== '') {
            try {
                $availResolutionSvc = new \Yatra\Services\AvailabilityResolutionService();
                $resolvedAvailabilityForWaitlist = $availResolutionSvc->resolveAvailabilityForDate(
                    $trip_id,
                    $travel_date,
                    $departure_time !== '' ? $departure_time : null
                );
            } catch (\Throwable $e) {
                // Leave null; legacy checkout without strict availability still works
            }
        }

        $isWaitlistCheckout = false;

        if ($resolvedAvailabilityForWaitlist !== null) {
            $availStatus = (string) ($resolvedAvailabilityForWaitlist->status ?? 'available');
            if (in_array($availStatus, ['blocked', 'closed', 'cancelled', 'unavailable'], true)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('This departure is not open for booking.', 'yatra'),
                    'code' => 'date_blocked',
                ], 400);
            }
            // Booking cutoff, by the same rule the trip page uses to hide the date
            // (an unset cutoff on a departure date or rule counts as 24 hours).
            // Before 3.3.5 only an explicit cutoff was checked, so a date the page
            // no longer offered could still be booked from an old tab or a direct
            // link. Flexible trips (no schedule) have no cutoff, as before.
            $availSource = (string) ($resolvedAvailabilityForWaitlist->source ?? '');
            if (
                in_array($availSource, ['availability_date', 'recurring_rule'], true)
                && \Yatra\Services\AvailabilityResolutionService::isPastBookingCutoff($resolvedAvailabilityForWaitlist)
                && apply_filters('yatra_checkout_enforce_booking_cutoff', true, $resolvedAvailabilityForWaitlist, $trip_id)
            ) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('Bookings for this date have closed. Please choose another date.', 'yatra'),
                    'code' => 'booking_cutoff',
                ], 400);
            }
            // Respect explicit sold_out even if seats_available is stale — waitlist only if allowed
            if ($availStatus === 'sold_out') {
                if (\Yatra\Services\WaitlistService::canJoinWaitlist($trip, $resolvedAvailabilityForWaitlist, $travelers_count)) {
                    $isWaitlistCheckout = true;
                } else {
                    return new WP_REST_Response([
                        'success' => false,
                        'message' => (string) apply_filters('yatra_checkout_sold_out_message', __('This departure is sold out.', 'yatra'), $resolvedAvailabilityForWaitlist, $trip_id),
                        'code' => 'sold_out',
                    ], 400);
                }
            }
        }

        if (
            !$isWaitlistCheckout
            && \Yatra\Services\WaitlistService::isInsufficientSeats($resolvedAvailabilityForWaitlist, $travelers_count)
        ) {
            if (\Yatra\Services\WaitlistService::canJoinWaitlist($trip, $resolvedAvailabilityForWaitlist, $travelers_count)) {
                $isWaitlistCheckout = true;
            } else {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => (string) apply_filters('yatra_checkout_sold_out_message', __('This departure is full. Waitlist is not available for this trip or date.', 'yatra'), $resolvedAvailabilityForWaitlist, $trip_id),
                    'code' => 'sold_out',
                ], 400);
            }
        }

        /**
         * Last check before a checkout booking is created: return a WP_Error
         * to refuse it (its message is shown to the customer). Runs after
         * the capacity / waitlist checks.
         *
         * @since 3.3.0
         *
         * @param null|\WP_Error $error   Null to allow.
         * @param array          $data    The checkout request.
         * @param array          $session The booking session.
         * @param array          $context trip_id, travel_date, departure_time, travelers_count, is_waitlist.
         */
        $preCreateError = apply_filters('yatra_checkout_pre_create_error', null, is_array($data) ? $data : [], is_array($session) ? $session : [], [
            'trip_id' => (int) $trip_id,
            'travel_date' => (string) $travel_date,
            'departure_time' => (string) $departure_time,
            'travelers_count' => (int) $travelers_count,
            'is_waitlist' => (bool) $isWaitlistCheckout,
        ]);
        if (is_wp_error($preCreateError)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $preCreateError->get_error_message(),
                'code' => (string) $preCreateError->get_error_code(),
            ], 400);
        }

        // Pickup point the customer chose (trips that list pickup points).
        $pickup_point_id = isset($data['pickup_point']) && is_scalar($data['pickup_point'])
            ? sanitize_key((string) $data['pickup_point'])
            : '';
        $pickup_point = null;
        if (!$isLinkedBooking) {
            $pickupError = \Yatra\Services\PickupPointService::validateChoice((int) $trip_id, $pickup_point_id);
            if ($pickupError !== '') {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $pickupError,
                    'code' => 'pickup_point',
                    'errors' => ['pickup_point' => [$pickupError]],
                ], 400);
            }
            $pickup_point = $pickup_point_id !== '' ? \Yatra\Services\PickupPointService::find((int) $trip_id, $pickup_point_id) : null;
        }

        // Generate booking reference using the same method as BookingService
        $bookingRepository = new \Yatra\Repositories\BookingRepository();
        $booking_reference = $bookingRepository->generateReference();

        Logger::debug('Yatra booking create: pricing and payment selection', [
            'context' => 'booking_create_rest',
            'trip_id' => $trip_id,
            'booking_reference' => $booking_reference,
            'flexible_payments_enabled' => (bool) apply_filters('yatra_flexible_payments_enabled', false),
            'payment_method' => $payment_method,
            'payment_gateway' => $payment_gateway,
            'total_amount' => round((float) $total_amount, 4),
            'amount_due' => round((float) $amount_due, 4),
            'deposit_percentage' => (int) apply_filters('yatra_deposit_percentage', 20, ['trip_id' => $trip_id]),
            'partial_percentage' => (int) apply_filters('yatra_partial_payment_percentage', 30, ['trip_id' => $trip_id]),
        ]);

        // Prepare contact data
        $contact_data = [
            'first_name' => sanitize_text_field($contact_first_name),
            'last_name' => sanitize_text_field($contact_last_name),
            'email' => sanitize_email($contact_email),
            'phone' => sanitize_text_field($contact_phone),
            'country' => sanitize_text_field($contact_country),
            'nationality' => sanitize_text_field($contact_nationality),
            'address' => sanitize_text_field($contact_address),
        ];
        // Persist every submitted contact_* field (incl. CUSTOM fields the
        // operator added to the form) so the data isn't lost and is usable as
        // {{contact_<id>}} email variables. Built-in keys above are not overwritten.
        foreach ($data as $field_key => $field_value) {
            if (is_string($field_key) && strpos($field_key, 'contact_') === 0 && is_scalar($field_value)) {
                $field_id = substr($field_key, strlen('contact_'));
                if ($field_id === '' || $field_id === 'data') {
                    continue;
                }
                // A phone widget's `<field>_country` companion is folded into the
                // phone value below, not stored as its own field.
                if (substr($field_id, -8) === '_country' && isset($data[substr($field_key, 0, -8)])) {
                    continue;
                }
                if (isset($contact_data[$field_id])) {
                    continue;
                }
                $field_string = (string) $field_value;
                // Custom phone field: combine national number + country companion.
                if (isset($data[$field_key . '_country'])) {
                    $field_string = \Yatra\Helpers\FormatHelper::combineInternationalPhone(
                        $field_string,
                        (string) $data[$field_key . '_country']
                    );
                }
                $contact_data[$field_id] = sanitize_text_field($field_string);
            }
        }

        // Coupon rules that depend on who is booking (uses per customer,
        // first-time customers only) — only knowable once the email is in.
        $applied_coupon = (string) ($pricing['coupon_discount']['code'] ?? '');
        if (!$isLinkedBooking && $applied_coupon !== '' && (float) ($pricing['coupon_discount']['calculated_amount'] ?? 0) > 0) {
            $coupon_refusal = (new \Yatra\Services\DiscountService())->customerRestriction($applied_coupon, (string) ($contact_data['email'] ?? ''));
            if ($coupon_refusal !== null) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $coupon_refusal . ' ' . __('Remove the coupon to continue.', 'yatra'),
                ], 400);
            }
        }

        // Prepare emergency contact data
        $emergency_data = [
            'name' => sanitize_text_field($emergency_name),
            'phone' => sanitize_text_field($emergency_phone),
            'relationship' => sanitize_text_field($emergency_relationship),
        ];
        // Same dynamic capture for emergency_* custom fields.
        foreach ($data as $field_key => $field_value) {
            if (is_string($field_key) && strpos($field_key, 'emergency_') === 0 && is_scalar($field_value)) {
                $field_id = substr($field_key, strlen('emergency_'));
                if ($field_id === '' || $field_id === 'contact') {
                    continue;
                }
                if (substr($field_id, -8) === '_country' && isset($data[substr($field_key, 0, -8)])) {
                    continue;
                }
                if (isset($emergency_data[$field_id])) {
                    continue;
                }
                $field_string = (string) $field_value;
                if (isset($data[$field_key . '_country'])) {
                    $field_string = \Yatra\Helpers\FormatHelper::combineInternationalPhone(
                        $field_string,
                        (string) $data[$field_key . '_country']
                    );
                }
                $emergency_data[$field_id] = sanitize_text_field($field_string);
            }
        }
        
        // Sanitize travelers data
        $sanitized_travelers = [];
        foreach ($travelers as $traveler) {
            if (is_array($traveler)) {
                $sanitized_traveler = [];
                foreach ($traveler as $key => $value) {
                    $sk = sanitize_key((string) $key);
                    // Skip a phone widget's `<field>_country` companion; it is
                    // folded into the phone value in the pass below.
                    if (substr($sk, -8) === '_country' && isset($traveler[substr((string) $key, 0, -8)])) {
                        continue;
                    }
                    if (is_array($value)) {
                        $sanitized_traveler[$sk] = array_map(static function ($v) {
                            return sanitize_text_field(is_scalar($v) ? (string) $v : '');
                        }, $value);
                    } else {
                        $sanitized_traveler[$sk] = sanitize_text_field((string) $value);
                    }
                }
                // Combine each phone field with its country companion (national
                // number + dial code → "+<dial><digits>").
                foreach (array_keys($sanitized_traveler) as $tk) {
                    $companion = $tk . '_country';
                    if (isset($traveler[$companion]) && is_string($sanitized_traveler[$tk])) {
                        $sanitized_traveler[$tk] = \Yatra\Helpers\FormatHelper::combineInternationalPhone(
                            (string) $sanitized_traveler[$tk],
                            (string) $traveler[$companion]
                        );
                    }
                }
                $sanitized_travelers[] = $sanitized_traveler;
            }
        }

        // Trip age limits (3.3): a traveller whose date of birth puts them
        // outside the trip's ages on the travel date can't be booked. Only
        // checked when a date of birth was given.
        if (!$isLinkedBooking) {
            $ageError = self::travellerAgeError($trip, $sanitized_travelers, (string) $travel_date);
            if ($ageError !== '') {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $ageError,
                    'code' => 'traveller_age',
                ], 400);
            }
        }

        // ========================================
        // CREATE WORDPRESS USER ACCOUNT (if requested)
        // ========================================
        $user_id = get_current_user_id();
        $create_account = !empty($data['create_account']) && !empty($data['account_password']);
        
        if (!$user_id && $create_account && !empty($data['account_password'])) {
            // Passwords are taken as typed (WordPress hashes them; they are never
            // output). sanitize_text_field() changed them: it dropped "%" followed
            // by two hex digits ("Zomer%2025" became "Zomer25"), text after "<",
            // and repeated or surrounding spaces, so the customer's own password
            // then failed at login.
            $account_password = is_scalar($data['account_password']) ? (string) $data['account_password'] : '';
            $account_password_confirm = is_scalar($data['account_password_confirm'] ?? '') ? (string) ($data['account_password_confirm'] ?? '') : '';
            
            // Validate password
            if (strlen($account_password) < 8) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('Password must be at least 8 characters long.', 'yatra'),
                ], 400);
            }
            
            if ($account_password !== $account_password_confirm) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('Passwords do not match.', 'yatra'),
                ], 400);
            }
            
            // Check if user already exists
            if (email_exists($contact_email)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('An account with this email already exists. Please log in.', 'yatra'),
                ], 400);
            }
            
            // Create WordPress user
            $username = sanitize_user(current(explode('@', $contact_email)));
            $original_username = $username;
            $counter = 1;
            
            while (username_exists($username)) {
                $username = $original_username . $counter;
                $counter++;
            }
            
            // Stored the way wp-login.php checks it (see PasswordHelper).
            $user_id = wp_create_user($username, \Yatra\Helpers\PasswordHelper::forWordPress($account_password), $contact_email);
            
            if (is_wp_error($user_id)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => wp_strip_all_tags($user_id->get_error_message()),
                ], 400);
            }
            
            // Assign Yatra Customer role
            $user = new \WP_User($user_id);
            $user->set_role('yatra_customer');
            \Yatra\Helpers\PasswordHelper::markWordPressForm((int) $user_id);
            
            // Update user meta with contact information
            wp_update_user([
                'ID' => $user_id,
                'first_name' => $contact_data['first_name'],
                'last_name' => $contact_data['last_name'],
                'display_name' => $contact_data['first_name'] . ' ' . $contact_data['last_name'],
            ]);
            
            if (!empty($contact_phone)) {
                update_user_meta($user_id, 'billing_phone', $contact_phone);
                update_user_meta($user_id, 'phone', $contact_phone);
            }
            
            if (!empty($contact_country)) {
                update_user_meta($user_id, 'billing_country', $contact_country);
            }
            
            if (!empty($contact_address)) {
                update_user_meta($user_id, 'billing_address_1', $contact_address);
            }
            
            // Auto-login the user
            wp_set_current_user($user_id);
            wp_set_auth_cookie($user_id);
        }
        
        // ========================================
        // CREATE OR UPDATE CUSTOMER
        // ========================================
        // Customers are separate from WordPress users - this is for CRM purposes
        $customer_id = null;
        try {
            $customer_id = $this->customerRepository->findOrCreate([
                'user_id' => $user_id ?: null,
                'first_name' => $contact_data['first_name'],
                'last_name' => $contact_data['last_name'],
                'email' => $contact_data['email'],
                'phone' => $contact_data['phone'],
                'address' => $contact_data['address'],
                'country' => $contact_data['country'],
                // Date of birth and nationality are collected from the LEAD
                // TRAVELLER, not the contact section — a default form has no such
                // contact fields, so reading them from $contact_data meant they
                // were always blank and the customer was asked for them a second
                // time on their profile. Index 0 is always the lead traveller.
                // The repository only ever fills a blank, so a profile the
                // customer has curated is never overwritten by a booking.
                'nationality' => $contact_data['nationality'] !== ''
                    ? $contact_data['nationality']
                    : (string) ($sanitized_travelers[0]['nationality'] ?? ''),
                'date_of_birth' => (string) ($sanitized_travelers[0]['date_of_birth'] ?? ''),
                'gender' => (string) ($sanitized_travelers[0]['gender'] ?? ''),
                'emergency_name' => $emergency_data['name'],
                'emergency_phone' => $emergency_data['phone'],
                'emergency_relationship' => $emergency_data['relationship'],
                'newsletter_optin' => !empty($data['subscribe_newsletter']),
                'total_spent' => $total_amount,
                'source' => 'booking',
            ]);
        } catch (\Exception $e) {
            // Log error but continue - customer creation is not critical
            }

        // Create booking using BookingService
        $booking_service = new \Yatra\Services\BookingService();

        $is_offline_gateway = $this->isOfflineGateway($payment_gateway);

        // Ensure DB availability row is linked so inventory sync can subtract seats after booking.
        if (!$isWaitlistCheckout && empty($availability_id) && $trip_id > 0 && $travel_date !== '') {
            try {
                $dtForResolve = is_string($departure_time) ? trim($departure_time) : '';
                $dtForResolve = $dtForResolve !== '' ? $dtForResolve : null;
                $resolvedCheckout = (new \Yatra\Services\AvailabilityResolutionService())->resolveAvailabilityForDate(
                    $trip_id,
                    sanitize_text_field($travel_date),
                    $dtForResolve
                );
                if (is_object($resolvedCheckout)
                    && ($resolvedCheckout->source ?? '') === 'availability_date'
                    && isset($resolvedCheckout->id)
                    && is_numeric($resolvedCheckout->id)
                    && (int) $resolvedCheckout->id > 0) {
                    $availability_id = (int) $resolvedCheckout->id;
                }
            } catch (\Throwable $e) {
                // Recurring / trip-default checkout: no single availability_dates row
            }
        }

        // Always defer createBooking's copy: session sends one rich confirmation at the end, or
        // transactional confirmation before payment redirect (see processPaymentGateway returns).
        $booking_data = [
            'reference' => $booking_reference,
            'trip_id' => $trip_id,
            'customer_id' => $customer_id,
            'user_id' => $user_id ?: null,
            'contact_first_name' => $contact_data['first_name'],
            'contact_last_name' => $contact_data['last_name'],
            'contact_email' => $contact_data['email'],
            'contact_phone' => $contact_data['phone'],
            'contact_country' => $contact_data['country'],
            'contact_data' => wp_json_encode($contact_data),
            'emergency_contact' => wp_json_encode($emergency_data),
            'travel_date' => sanitize_text_field($travel_date),
            'availability_id' => !empty($availability_id) ? (int) $availability_id : null,
            'departure_time' => is_string($departure_time) ? trim($departure_time) : '',
            'travelers_count' => $travelers_count,
            'total_amount' => $total_amount,
            'amount_paid' => 0,
            'amount_due' => $amount_due,
            'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
            'discount_amount' => $discount_amount,
            'discount_code' => $discount_code,
            'payment_method' => $payment_method,
            'payment_gateway' => $payment_gateway,
            'status' => 'pending',
            'special_requests' => sanitize_textarea_field($data['special_requests'] ?? ''),
            'newsletter_optin' => !empty($data['subscribe_newsletter']) ? 1 : 0,
            'ip_address' => $this->getClientIp(),
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
            // Tax fields
            'subtotal' => $subtotal_before_discount,
            'tax_amount' => $total_tax_amount,
            'tax_rate' => $tax_rate,
            'tax_inclusive' => $tax_inclusive,
            'tax_details' => wp_json_encode($tax_breakdown),
            // Itinerary costs
            'itinerary_costs' => wp_json_encode($pricing['itinerary_costs'] ?? []),
            'itinerary_costs_total' => ($pricing['itinerary_costs_total'] ?? 0),
            'skip_initial_customer_confirmation' => true,
        ];

        if ($isWaitlistCheckout && $resolvedAvailabilityForWaitlist) {
            $booking_data['availability_id'] = (int) $resolvedAvailabilityForWaitlist->id;
            $booking_data['status'] = 'waitlist';
            // Preserve the customer's real OFFLINE gateway + deposit/partial
            // choice (Bank Transfer / Pay Later). No charge is taken for a
            // waitlisted slot regardless, and waitlist promotion only flips the
            // status — it never restores the selection — so pinning to
            // pay_later/full here would permanently drop the chosen gateway AND
            // wipe the deposit (BookingService recomputes amount_due from
            // payment_method). Online gateways stay deferred to pay_later/full
            // since a card can't be charged for a non-guaranteed slot.
            if (!$is_offline_gateway) {
                $booking_data['payment_gateway'] = 'pay_later';
                $booking_data['payment_method'] = 'full';
            }
        }

        // Hold the booking in `pending_verification` until the guest
        // clicks the magic link. Payment is initiated only after the
        // status flips to 'pending' (in the verify-email endpoint).
        // We also pin the gateway to `pay_later` here because the
        // payment selection at this point would otherwise lock the
        // operator into a specific gateway before the customer has
        // even confirmed their email — better to defer that choice
        // until verification completes and the regular checkout
        // resumes.
        if ($needs_email_verification && !$isWaitlistCheckout) {
            $booking_data['status'] = 'pending_verification';
            // Defer the gateway choice ONLY for online gateways: a real charge
            // would otherwise lock the customer into a gateway before they have
            // confirmed their email. For OFFLINE gateways (Bank Transfer / Pay
            // Later) there is no charge to defer, and the verify-email endpoint
            // does not restore the selection afterwards — so pinning to
            // pay_later/full here would permanently drop the customer's chosen
            // gateway AND their deposit/partial amount (BookingService recomputes
            // amount_due from payment_method, so 'full' wipes the deposit).
            // Preserve the real selection for offline gateways.
            if (!$is_offline_gateway) {
                $booking_data['payment_gateway'] = 'pay_later';
                $booking_data['payment_method'] = 'full';
            }
        }

        // Pressing Book Now twice used to mint a second booking and a second
        // reference, because nothing here remembered the first one — and with the
        // card step still ahead, an abandoned or declined attempt left that
        // booking behind every time. An identical resubmit now resumes the
        // booking it already created: same reference, no second row, no second
        // email, and the payment step below runs again so the customer can retry
        // the card against it.
        $checkoutKeyParts = [
            'token'     => (string) ($data['booking_token'] ?? ($_SESSION['yatra_booking_token'] ?? '')),
            'session'   => (string) ($session['session_id'] ?? ''),
            'email'     => (string) ($contact_data['email'] ?? ''),
            'trip'      => (int) $trip_id,
            'date'      => (string) $travel_date,
            'travelers' => (int) $travelers_count,
            'total'     => (string) $total_amount,
            'method'    => (string) $payment_method,
            'gateway'   => (string) $payment_gateway,
            'waitlist'  => $isWaitlistCheckout ? 1 : 0,
            'pickup'    => (string) ($pickup_point['id'] ?? ''),
            'stay'      => (string) ($pricing['accommodation']['id'] ?? ''),
            'insurance' => isset($pricing['travel_insurance']) ? (!empty($pricing['travel_insurance']['accepted']) ? 'y' : (!empty($pricing['travel_insurance']['answered']) ? 'n' : '')) : '',
            // The details the customer typed. Included so that correcting any of
            // them and resubmitting is a new submission rather than a silent
            // no-op against the booking that still holds the old values. Hashed
            // because only equality matters and the arrays are large.
            'details'   => md5((string) wp_json_encode([
                $contact_data,
                $emergency_data,
                $sanitized_travelers,
            ])),
        ];

        /**
         * Filter what makes two checkout submissions "the same", so an extension
         * whose state changes the booking (for example the travel agency the
         * booking is made for) starts a new booking instead of resuming one
         * created without that state. Only add parts; the scope keys (token,
         * session, email) are reserved.
         *
         * @since 3.2.0
         *
         * @param array $checkoutKeyParts Key parts.
         * @param array $data             Submitted checkout data.
         * @param array $session          Booking session.
         */
        $filteredKeyParts = apply_filters('yatra_checkout_idempotency_parts', $checkoutKeyParts, is_array($data) ? $data : [], is_array($session) ? $session : []);
        if (is_array($filteredKeyParts)) {
            foreach (['token', 'session', 'email'] as $reserved) {
                $filteredKeyParts[$reserved] = $checkoutKeyParts[$reserved];
            }
            $checkoutKeyParts = $filteredKeyParts;
        }
        $checkoutKey = $this->checkoutIdempotencyKey($checkoutKeyParts);

        // Two submits of the same checkout at the same moment (a double tap on a
        // phone, a retried request) both found no booking yet and both created
        // one. Hold a lock per checkout from the lookup until the booking is
        // remembered, so the second waits and then resumes the first. If the
        // lock can't be had in time the checkout goes on as before.
        global $wpdb;
        $checkoutLock = $checkoutKey !== '' ? 'yatra_ckl_' . substr(md5($checkoutKey), 0, 32) : '';
        $checkoutLocked = $checkoutLock !== ''
            && (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 15)', $checkoutLock)) === '1';
        try {

        $resumedBooking = $this->resumableCheckoutBooking($checkoutKey);
        $isResumedCheckout = $resumedBooking !== null;

        if ($isResumedCheckout) {
            $booking_id = (int) $resumedBooking->id;
        } else {
            try {
                $booking = $booking_service->createBooking($booking_data);
                // BookingService returns ['success'=>bool, 'booking_id'=>int, ...]
                $booking_id = $booking['booking_id'] ?? $booking['id'] ?? null;
                if (empty($booking['success'])) {
                    return new WP_REST_Response([
                        'success' => false,
                        'message' => $booking['message'] ?? __('Failed to create booking. Please try again.', 'yatra'),
                        'error'   => $booking['message'] ?? '',
                        'errors'  => $booking['errors'] ?? null,
                    ], 500);
                }
            } catch (\Exception $e) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('Failed to create booking. Please try again.', 'yatra'),
                    'error' => $e->getMessage(),
                ], 500);
            }

            if (!empty($booking_id) && $pickup_point !== null) {
                \Yatra\Services\PickupPointService::saveOnBooking((int) $booking_id, $pickup_point);
            }
            if (!empty($booking_id) && is_array($pricing)) {
                \Yatra\Services\CheckoutChoiceService::saveOnBooking((int) $booking_id, $pricing);
            }
            if (!empty($booking_id) && (float) ($pricing['booking_fee'] ?? 0) > 0) {
                \Yatra\Services\BookingFeeService::saveOnBooking((int) $booking_id, (float) $pricing['booking_fee'], \Yatra\Services\BookingFeeService::settings()['label']);
            }

            if (!empty($booking_id) && $checkoutKey !== '') {
                // Long enough to cover a customer going away to fix their card
                // and coming back, short enough that a later, deliberate booking
                // of the same trip is never absorbed into it.
                set_transient($checkoutKey, (int) $booking_id, 30 * MINUTE_IN_SECONDS);
            }
            // Remembered so a card retry re-prices this booking with its coupon
            // even when it took the coupon's last use (DiscountService::usageCount).
            if (!empty($booking_id) && !empty($discount_code) && !$isLinkedBooking && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['yatra_coupon_checkout_booking'] = (int) $booking_id;
            }
            if (!empty($booking_id)) {
                /**
                 * A booking was just created by the public checkout (once per
                 * booking: not for a resumed checkout). Linked cart bookings
                 * pass $is_linked = true.
                 *
                 * @since 3.2.0
                 */
                do_action('yatra_checkout_booking_created', (int) $booking_id, is_array($data) ? $data : [], is_array($session) ? $session : [], (bool) $isLinkedBooking);
            }
        }

        } finally {
            if ($checkoutLocked) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $checkoutLock));
            }
        }

        if (empty($booking_id)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Failed to create booking. Please try again.', 'yatra'),
                'error' => __('Booking ID was not generated.', 'yatra'),
            ], 500);
        }

        if (!$isResumedCheckout && $isWaitlistCheckout && $resolvedAvailabilityForWaitlist) {
            // Counted against the booking, not the submission: a resumed
            // checkout must not claim the waitlist seats a second time.
            \Yatra\Services\WaitlistService::incrementAvailabilityWaitlistCount(
                (int) $resolvedAvailabilityForWaitlist->id,
                $travelers_count
            );
        }

        // Get the actual booking reference from database
        $bookingRepository = new \Yatra\Repositories\BookingRepository();
        $saved_booking = $bookingRepository->find($booking_id);
        if ($saved_booking && !empty($saved_booking->reference)) {
            $booking_reference = $saved_booking->reference;
        }

        // ========================================
        // SAVE ADDITIONAL SERVICES (Premium Feature)
        // ========================================
        /**
         * Action: Save additional services for the booking
         * Allows premium modules to save selected services with the booking
         * 
         * @param int $booking_id The booking ID
         * @param int $trip_id The trip ID
         * @param array $data The booking request data (contains selected_services)
         * @param int $travelers_count Total number of travelers
         * @param int $duration_days Trip duration in days
         * @param float $base_amount Trip base price (pre-services, pre-discount) —
         *        the authoritative base used by the pricing engine for this
         *        booking. Listeners persisting percentage-type services price
         *        them against this exact value so the saved line-items reconcile
         *        with the charged total. Added in a backward-compatible way:
         *        existing 5-arg listeners simply ignore it.
         * @since 3.0.0
         */
        // Normalise: Pro module reads $data['selected_services'], frontend sends $data['additional_services']
        if (!isset($data['selected_services'])) {
            $data['selected_services'] = $data['additional_services']
                ?? $session['additional_services']
                ?? [];
        }
        if (!is_array($data['selected_services'])) {
            $data['selected_services'] = [];
        }
        $data['selected_services'] = array_map('intval', $data['selected_services']);
        do_action('yatra_booking_save_services', $booking_id, $trip_id, $data, $travelers_count, (int) ($trip->duration_days ?? 1), (float) ($pricing['base_amount'] ?? 0));

        // ========================================
        // SAVE TRAVELLERS TO NORMALIZED TABLES
        // ========================================
        // Each traveller is saved to yatra_booking_travellers table
        // Their dynamic fields are saved to yatra_booking_traveller_meta table
        // Skipped on a resumed checkout: these rows were written on the first
        // submission and the idempotency key covers the party, so re-inserting
        // them would only duplicate the travellers.
        if (!$isResumedCheckout) {
            foreach ($sanitized_travelers as $index => $traveler_fields) {
                // First traveller (index 0) is always the lead traveller
                $is_lead = ($index === 0);

                // Create traveller record with all their fields stored in meta
                $this->travellerRepository->create(
                    $booking_id,
                    $index,
                    $is_lead,
                    $traveler_fields
                );
            }
        }

        if ($isWaitlistCheckout && $resolvedAvailabilityForWaitlist) {
            yatra_clear_booking_session();
            if (!$isResumedCheckout && $settings['booking_confirmation']) {
                $booking_service->sendNewBookingTransactionalConfirmation((int) $booking_id);
            }

            return new WP_REST_Response([
                'success' => true,
                'message' => __('You are on the waitlist. We will contact you if a space opens up.', 'yatra'),
                'data' => [
                    'booking_id' => $booking_id,
                    'reference' => $booking_reference,
                    'status' => 'waitlist',
                    'waitlist' => true,
                    'redirect_url' => $this->getConfirmationUrl($booking_reference),
                    'customer_email' => $contact_data['email'],
                    'customer_name' => trim($contact_data['first_name'] . ' ' . $contact_data['last_name']),
                    'trip_id' => $trip_id,
                    'trip_date' => $travel_date,
                    'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
                    'total_amount' => $total_amount,
                    'amount_due' => $amount_due,
                ],
            ]);
        }

        // Departure link + booked_count: handled inside BookingService::createBooking (and inventory sync hooks).
        // Persist travel window on the booking row for reporting (optional columns).
        if (!empty($travel_date)) {
            try {
                $start_date = $travel_date;
                $duration_days = !empty($trip->duration_days) ? (int) $trip->duration_days : 1;
                $end_date = date('Y-m-d', strtotime($start_date . ' + ' . ($duration_days - 1) . ' days'));
                $bookingColumns = $this->bookingRepository->getTableColumns();
                $bookingUpdateData = [];
                if (in_array('start_date', $bookingColumns, true)) {
                    $bookingUpdateData['start_date'] = $start_date;
                }
                if (in_array('end_date', $bookingColumns, true)) {
                    $bookingUpdateData['end_date'] = $end_date;
                }
                if ($bookingUpdateData !== []) {
                    $this->bookingRepository->update($booking_id, $bookingUpdateData);
                }
            } catch (\Exception $e) {
                // Non-fatal
            }
        }

        // Clear booking session
        yatra_clear_booking_session();

        // ========================================
        // GUEST EMAIL VERIFICATION — INTERCEPT
        // ========================================
        // Booking row + travelers + services are already saved at
        // this point with status='pending_verification'. Send the
        // magic-link email, return a structured "check your email"
        // response, and DO NOT initiate payment. The customer's
        // click on the verify-email endpoint transitions the booking
        // to 'pending' and emits the payment-continuation URL.
        if ($needs_email_verification) {
            // A resubmit resumes the same booking, so the link that was already
            // emailed is still valid — but a customer who never received it must
            // still be able to get another by submitting again. Throttle rather
            // than suppress: one verification email per booking per few minutes,
            // so pressing the button repeatedly sends one mail, not one each.
            $verifyThrottleKey = 'yatra_verify_sent_' . (int) $booking_id;
            $verifyAlreadySent = $isResumedCheckout && get_transient($verifyThrottleKey);

            $verify_url = \Yatra\Services\GuestVerificationTokenService::buildVerifyUrl(
                (int) $booking_id,
                (string) $contact_data['email']
            );

            // Variables piped into the template email. All standard
            // booking merge tags resolve normally (the row exists);
            // we also pass intro_paragraph + footer_note + the
            // expiry banner so operators that haven't customised
            // the template still get good defaults.
            $email_vars = [];
            if ($saved_booking !== null) {
                $email_vars = \Yatra\Services\TransactionalEmailTemplateService::variablesFromBooking($saved_booking);
            }
            // Belt-and-braces: ensure customer name + email are
            // populated even when variablesFromBooking returned an
            // empty shell (which shouldn't happen, but if it does
            // we don't want the email to render "Hi ,").
            $email_vars['customer_email'] = (string) ($email_vars['customer_email'] ?? $contact_data['email']);
            $email_vars['customer_name'] = (string) ($email_vars['customer_name']
                ?? trim(($contact_data['first_name'] ?? '') . ' ' . ($contact_data['last_name'] ?? '')));
            $email_vars['customer_first_name'] = (string) ($email_vars['customer_first_name']
                ?? ($contact_data['first_name'] ?? ''));
            $email_vars['verification_link'] = $verify_url;
            $email_vars['intro_paragraph'] = __(
                "Thanks for booking with us! To confirm this is really your email, please click the button below. Your booking is held for you in the meantime — payment isn't taken until you verify.",
                'yatra'
            );
            $email_vars['footer_note'] = __(
                "If you didn't make this booking, you can safely ignore this email — no charges have been made.",
                'yatra'
            );
            $email_vars['expiry_notice_html'] = '<strong>'
                . esc_html__('This link expires in 48 hours.', 'yatra')
                . '</strong>';

            // Guest-checkout verification prefers the operator's CONFIGURED
            // customer verification template so their customisation is honoured
            // (the guest system template was consolidated away — using the guest
            // type always fell back to the built-in default and ignored the
            // configured one). This email MUST still carry the verification link
            // — a guest can't complete the booking without it — so we only fall
            // back to the built-in GUEST default when the effective customer
            // template would omit {{verification_link}} (an operator can, and on
            // real sites does, customise that template and drop the tag). The
            // check respects Pro-owned DB templates too. Booking copy is injected
            // above via intro_paragraph / footer_note / expiry merge vars.
            //
            // Keep the booking-specific SUBJECT line ("Verify your email to
            // complete your booking") that guests saw before the guest template
            // was consolidated away — reusing the customer template body must not
            // drag along the account-oriented "Verify your email address"
            // subject. This is honoured additively by the renderer / Pro sender
            // via the reserved `_subject_override` var, so only this guest send
            // is affected. Computed before it is stored, so the render below
            // resolves the clean guest subject (no self-reference).
            $email_vars['_subject_override'] = \Yatra\Services\TransactionalEmailTemplateService::render(
                \Yatra\Services\TransactionalEmailTemplateService::TYPE_GUEST_EMAIL_VERIFICATION,
                $email_vars
            )['subject'];
            $verificationEmailSent = false;
            if ($verifyAlreadySent) {
                // Throttled: the link from the first submission is still valid
                // and still in their inbox. Treat it as sent so the fallback
                // below does not mail a second copy either.
                $verificationEmailSent = true;
            } elseif (\Yatra\Services\TransactionalEmailTemplateService::templateRendersVerificationLink(
                \Yatra\Services\TransactionalEmailTemplateService::TYPE_CUSTOMER_EMAIL_VERIFICATION
            )) {
                $verificationEmailSent = \Yatra\Services\TransactionalEmailTemplateService::sendIfEnabled(
                    \Yatra\Services\TransactionalEmailTemplateService::TYPE_CUSTOMER_EMAIL_VERIFICATION,
                    (string) $contact_data['email'],
                    $email_vars
                );
            }
            // Guarantee a verification email even if the customer template would
            // drop the link OR its per-type toggle is disabled — a guest can't
            // complete checkout without it. The built-in GUEST default always
            // carries the link. sendIfEnabled() returns whether it actually sent,
            // so this only fires when the preferred send did not (no double send).
            if (!$verificationEmailSent) {
                \Yatra\Services\TransactionalEmailTemplateService::sendIfEnabled(
                    \Yatra\Services\TransactionalEmailTemplateService::TYPE_GUEST_EMAIL_VERIFICATION,
                    (string) $contact_data['email'],
                    $email_vars
                );
            }

            if (!$verifyAlreadySent) {
                set_transient($verifyThrottleKey, 1, 5 * MINUTE_IN_SECONDS);

                /**
                 * Fires when a guest is sent the "verify your email to complete
                 * your booking" link, so other channels (e.g. Pro WhatsApp
                 * "Customer email verification") can send it too. Not fired
                 * for throttled resubmits.
                 *
                 * @param int   $booking_id Held booking.
                 * @param array $email_vars Merge variables, incl. verification_link.
                 */
                do_action('yatra_account_email_verification', (int) $booking_id, $email_vars);
            }

            return new WP_REST_Response([
                'success' => true,
                'code' => 'email_verification_required',
                'message' => __(
                    "We've sent a verification email to your address. Click the link in that email to complete your booking — your spot is being held while you verify.",
                    'yatra'
                ),
                'data' => [
                    'booking_id' => $booking_id,
                    'reference' => $booking_reference,
                    'email' => $contact_data['email'],
                    'expires_in_seconds' => (int) apply_filters('yatra_guest_verification_ttl_seconds', 48 * 3600),
                ],
            ]);
        }

        // Check if this is an offline gateway
        $is_offline = $is_offline_gateway;

        // ========================================
        // OTHER BOOKINGS OF THIS CHECKOUT (Pro multi-trip cart)
        // ========================================
        // Lets an add-on create the other bookings paid by this checkout now
        // that this one exists. A WP_Error stops the checkout: nothing has been
        // charged yet, and this booking stays unpaid (and is reused when the
        // customer submits again).
        $charge_amount = (float) $amount_due;
        if ($isLinkedBooking) {
            if (!$is_offline && $amount_due > 0 && !empty(self::$linkedCheckout['defer_payment'])) {
                // Paid by the first booking's payment: no payment of its own.
                // Same email as the first booking gets before its payment.
                if (!$isResumedCheckout
                    && $settings['booking_confirmation']
                    && $this->shouldEmailWhilePaymentPending()
                ) {
                    $booking_service->sendNewBookingTransactionalConfirmation((int) $booking_id);
                }
                return new WP_REST_Response([
                    'success' => true,
                    'message' => __('Booking created.', 'yatra'),
                    'data' => [
                        'booking_id' => $booking_id,
                        'reference' => $booking_reference,
                        'amount_due' => (float) $amount_due,
                        'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
                        'payment_deferred' => true,
                    ],
                ]);
            }
        } else {
            $linked = apply_filters('yatra_checkout_linked_bookings', null, (int) $booking_id, is_array($data) ? $data : [], (string) $payment_gateway, is_array($session) ? $session : [], (bool) $is_offline);
            if (is_wp_error($linked)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $linked->get_error_message(),
                    'data' => [
                        'booking_id' => $booking_id,
                        'reference' => $booking_reference,
                    ],
                ], 400);
            }
            /**
             * The amount to charge for this checkout — this booking's amount
             * due, plus that of other bookings paid with it (multi-trip cart).
             */
            $charge_amount = max((float) $amount_due, (float) apply_filters('yatra_checkout_charge_amount', (float) $amount_due, (int) $booking_id, (string) $payment_gateway));
        }

        // For online gateways, create payment intent and return redirect URL
        if (!$is_offline && $charge_amount > 0) {
            // Build payment params - merge with request data so gateways can access their own tokens
            $payment_params = array_merge($data, [
                'booking_id' => $booking_id,
                'reference' => $booking_reference,
                'amount' => $charge_amount,
                'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
                'customer_email' => $contact_data['email'],
                'customer_name' => $contact_data['first_name'] . ' ' . $contact_data['last_name'],
                'trip_title' => $trip->title,
            ]);
            
            // Process payment based on gateway
            $payment_result = $this->processPaymentGateway($payment_gateway, $payment_params);
            
            if ($payment_result['success']) {
                // Handle redirect-based gateways (PayPal, eSewa, Khalti, etc.)
                if (!empty($payment_result['payment_url'])) {
                    // Payment has not happened yet — the customer is about to be
                    // sent to the gateway. See shouldEmailWhilePaymentPending().
                    if (!$isResumedCheckout
                        && $settings['booking_confirmation']
                        && $this->shouldEmailWhilePaymentPending()
                    ) {
                        $booking_service->sendNewBookingTransactionalConfirmation((int) $booking_id);
                    }
                    return new WP_REST_Response([
                        'success' => true,
                        'message' => __('Booking created. Redirecting to payment...', 'yatra'),
                        'data' => [
                            'booking_id' => $booking_id,
                            'reference' => $booking_reference,
                            'payment_url' => $payment_result['payment_url'],
                        ],
                    ]);
                }
                
                // Handle client-side payment gateways (Stripe, Razorpay, Square, etc.)
                if (!empty($payment_result['requires_action'])) {
                    // The card is collected and confirmed in the browser AFTER
                    // this response, so nothing has been paid at this point.
                    if (!$isResumedCheckout
                        && $settings['booking_confirmation']
                        && $this->shouldEmailWhilePaymentPending()
                    ) {
                        $booking_service->sendNewBookingTransactionalConfirmation((int) $booking_id);
                    }
                    return new WP_REST_Response([
                        'success' => true,
                        'message' => __('Booking created. Complete payment...', 'yatra'),
                        'data' => array_merge([
                            'booking_id' => $booking_id,
                            'reference' => $booking_reference,
                        ], $payment_result),
                    ]);
                }
            }
            
            // If payment processing failed, return error so user can fix the issue
            if (!$payment_result['success']) {
                $errorMessage = $payment_result['error'] ?? $payment_result['message'] ?? __('Payment processing failed. Please try again.', 'yatra');
                return new WP_REST_Response([
                    'success' => false,
                    'message' => $errorMessage,
                    'data' => [
                        'booking_id' => $booking_id,
                        'reference' => $booking_reference,
                        'payment_error' => true,
                    ],
                ]);
            }
        }

        // ========================================
        // DETERMINE BOOKING STATUS
        // ========================================
        // Priority (Auto-Confirm mode: none | online | all):
        // - 'all'    → confirm every booking here at checkout.
        // - 'online' → only a successful online gateway payment confirms
        //              (later); Pay Later follows its own setting below; other
        //              offline methods stay pending.
        // - 'none'   → per-method: pay_later uses auto_confirm_pay_later,
        //              bank_transfer stays pending, everything else pending.

        $booking_status = 'pending';
        $status_message = __('Booking received!', 'yatra');

        $auto_confirm_mode = $settings['auto_confirm_mode'] ?? 'none';
        if ($auto_confirm_mode === 'all') {
            // Confirm every booking immediately, regardless of payment.
            $booking_status = 'confirmed';
            $status_message = __('Booking confirmed!', 'yatra');
        } elseif ($auto_confirm_mode === 'online' && $payment_gateway !== 'pay_later') {
            // Only successful online payments auto-confirm (at payment
            // completion). Leave the booking pending at checkout; offline
            // methods (bank transfer) stay pending for the operator.
            $booking_status = 'pending';
            $status_message = __('Booking received!', 'yatra');
        } elseif ($payment_gateway === 'pay_later') {
            // "Auto-confirm Pay Later bookings" is its own setting (on by
            // default) and is honoured in every mode but 'all'. In 'online'
            // mode it used to be ignored, so a site showing the box ticked
            // left Pay Later bookings pending — and the expiry sweep then
            // cancelled them a day later.
            // Pay Later: Check the specific pay_later auto-confirm setting
            if ($settings['auto_confirm_pay_later']) {
                $booking_status = 'confirmed';
                $status_message = __('Booking confirmed! Payment will be collected later.', 'yatra');
            } else {
                $booking_status = 'pending';
                $status_message = __('Booking received! We will contact you to arrange payment.', 'yatra');
            }
        } elseif ($payment_gateway === 'bank_transfer') {
            // Bank Transfer: Always pending until payment is verified by admin
            $booking_status = 'pending';
            $status_message = __('Booking received! Please complete the bank transfer. We will confirm once payment is verified.', 'yatra');
        } elseif ($payment_gateway === 'cheque') {
            // Cheque (3.3): pending until the operator records the cleared cheque.
            $booking_status = 'pending';
            $status_message = __('Booking received! Please send your cheque. We will confirm once it has cleared.', 'yatra');
        }
        
        // Calculate booking expiry time for pending bookings
        $expiry_datetime = null;
        // Pay Later means the customer pays later: never an expiry deadline.
        // Nor any other "pay later" kind of method (e.g. Pay by invoice for agencies).
        if ($booking_status === 'pending' && !yatra_is_deferred_payment_gateway((string) $payment_gateway)
            && !in_array((string) $payment_gateway, \Yatra\Repositories\BookingRepository::expiryExemptGateways(), true)
            && $settings['booking_expiry_hours'] > 0) {
            $expiry_datetime = date('Y-m-d H:i:s', strtotime('+' . $settings['booking_expiry_hours'] . ' hours'));
        }
        
        // Set confirmed_at if auto-confirmed
        $confirmed_at = ($booking_status === 'confirmed') ? current_time('mysql') : null;
        
        // Update booking status with additional metadata
        $update_data = [
            'status' => $booking_status,
            'payment_status' => 'pending', // No payment made yet for offline gateways
        ];
        
        if ($confirmed_at) {
            $update_data['confirmed_at'] = $confirmed_at;
        }
        
        if ($expiry_datetime) {
            $update_data['expires_at'] = $expiry_datetime;
        }
        
        // Use repository to update booking
        $this->bookingRepository->update($booking_id, $update_data);

        /**
         * yatra_booking_created already fired from BookingService::createBooking — do not fire again here
         * (duplicate admin + Pro automation).
         *
         * Synthetic pending→confirmed on the same request duplicates Pro "booking.confirmed" sequences with the
         * checkout confirmation email. Skip by default; restore with:
         * add_filter('yatra_skip_checkout_autoconfirm_status_changed_event', '__return_false');
         */
        if ($booking_status === 'confirmed') {
            if (!apply_filters('yatra_skip_checkout_autoconfirm_status_changed_event', true, (int) $booking_id, 'pending', 'confirmed')) {
                do_action('yatra_booking_status_changed', (int) $booking_id, 'pending', 'confirmed');
            }
            // Trip Consent / Google Calendar listen on `yatra_booking_confirmed` (not fired by status_changed skip above).
            \yatra_trigger_booking_confirmed((int) $booking_id, 'pending');
        }

        // ========================================
        // SEND CONFIRMATION EMAIL
        // ========================================
        // Once per booking, not once per submit — a resumed checkout has already
        // had whatever email its first submission was entitled to.
        if (!$isResumedCheckout && $settings['booking_confirmation']) {
            $this->sendBookingConfirmationEmail($booking_id, $booking_reference, $trip, [
                'contact' => $contact_data,
                'emergency' => $emergency_data,
                'travelers' => $sanitized_travelers,
                'travel_date' => $travel_date,
                'payment_method' => $payment_method,
                'payment_gateway' => $payment_gateway,
                'total_amount' => $total_amount,
                'amount_due' => $amount_due,
                'booking_status' => $booking_status,
                'expiry_datetime' => $expiry_datetime,
            ]);
        }

        return new WP_REST_Response([
            'success' => true,
            'message' => $status_message,
            'data' => [
                'booking_id' => $booking_id,
                'reference' => $booking_reference,
                'status' => $booking_status,
                'payment_status' => 'pending',
                'redirect_url' => $this->getConfirmationUrl($booking_reference),
                'customer_email' => $contact_data['email'],
                'customer_name' => trim($contact_data['first_name'] . ' ' . $contact_data['last_name']),
                'trip_id' => $trip_id,
                'trip_date' => $travel_date,
                'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
                'amount' => $amount_due,
                'subtotal' => $subtotal_before_discount,
                'discount_amount' => $discount_amount,
                'discount_code' => $discount_code,
                'total_amount' => $total_amount,
            ],
        ]);
    }
    
    
    /**
     * Get confirmation page URL (see yatra_get_booking_confirmation_url()).
     */
    private function getConfirmationUrl(string $reference): string
    {
        return yatra_get_booking_confirmation_url($reference);
    }

    /**
     * Cache key identifying one checkout submission, for duplicate absorption.
     *
     * Deliberately covers everything the customer could have changed — trip,
     * date, party size, total, method, gateway, and the contact, emergency and
     * traveller details they typed. The key therefore only repeats for a
     * submission that is genuinely identical: press the button twice and the
     * second press is absorbed, but correct a mistyped email and resubmit and you
     * get a new booking carrying the correction, exactly as Yatra always did.
     * Leaving the typed details out of the key would have silently thrown that
     * correction away and handed back the booking with the wrong address on it.
     *
     * Scoped to the checkout session where there is one, and otherwise to the
     * contact email, so two different customers can never collide.
     *
     * @return string '' when there is nothing stable to key on, which disables
     *                duplicate absorption rather than guessing.
     */
    private function checkoutIdempotencyKey(array $parts): string
    {
        $scope = '';
        foreach (['token', 'session', 'email'] as $candidate) {
            $value = trim((string) ($parts[$candidate] ?? ''));
            if ($value !== '') {
                $scope = $candidate . ':' . $value;
                break;
            }
        }

        if ($scope === '') {
            return '';
        }

        unset($parts['token'], $parts['session'], $parts['email']);
        ksort($parts);

        // 32 chars of md5 keeps this inside the 172-char option-name limit that
        // applies to a transient on sites without an object cache.
        return 'yatra_cko_' . md5($scope . '|' . wp_json_encode($parts));
    }

    /**
     * The unpaid booking this submission already created, if it did.
     *
     * Only an unpaid booking that is still live is reusable. Once money has been
     * recorded against it, or it has been cancelled, refunded, failed or
     * completed, a repeat submission is a new booking and is treated as one.
     *
     * `confirmed` counts as reusable, which is not obvious: a pay-later booking
     * is auto-confirmed at checkout by default, so excluding it would have let
     * the very case this guard exists for -- pressing Book Now twice -- create a
     * second booking anyway. The transient is written only by the checkout that
     * created the booking and lives for 30 minutes, so a row reached through it
     * is this customer's own in-flight checkout rather than anything an operator
     * has since worked on.
     */
    private function resumableCheckoutBooking(string $key): ?object
    {
        if ($key === '') {
            return null;
        }

        $bookingId = (int) get_transient($key);
        if ($bookingId < 1) {
            return null;
        }

        $booking = (new \Yatra\Repositories\BookingRepository())->find($bookingId);
        if (!$booking) {
            delete_transient($key);
            return null;
        }

        $paid = (float) ($booking->amount_paid ?? 0) > 0
            || (string) ($booking->payment_status ?? '') === 'paid';

        $closed = in_array(
            (string) ($booking->status ?? ''),
            ['cancelled', 'refunded', 'failed', 'completed'],
            true
        );

        if ($paid || $closed) {
            delete_transient($key);
            return null;
        }

        return $booking;
    }

    /**
     * Should the customer be emailed while an online payment is still pending?
     *
     * The booking row and its reference are written before the card is charged,
     * because a gateway needs a booking to charge against. That leaves a window
     * in which the customer has a reference but has paid nothing, and until now
     * they were always sent the full booking confirmation in it — so a submit
     * with no card details produced a "confirmed" email for an unpaid booking,
     * and every resubmit produced another one.
     *
     * `pending_payment_email` lets the operator choose. It defaults to
     * 'confirmation', which is the long-standing behaviour, so an upgrade changes
     * nothing until they say otherwise.
     *
     * Deliberately consulted only on the online-gateway paths: a pay-later or
     * bank-transfer booking has no payment to wait for, and neither has a
     * booking with a zero balance, so suppressing their confirmation would just
     * lose a message the operator means to send.
     */
    private function shouldEmailWhilePaymentPending(): bool
    {
        $mode = (string) \Yatra\Services\SettingsService::get('pending_payment_email', 'confirmation');

        return strtolower(trim($mode)) !== 'after_payment';
    }

    /**
     * Whether the gateway completes without an external payment step (registry flag + fallback).
     */
    private function isOfflineGateway(string $gatewayId): bool
    {
        try {
            $registry = \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance();
            $gateway = $registry->get($gatewayId);
            if ($gateway) {
                return $gateway->isOffline();
            }
        } catch (\Throwable $e) {
            // Fall through to legacy IDs
        }

        return in_array($gatewayId, ['pay_later', 'bank_transfer'], true);
    }

    /**
     * Pay balance due on an existing booking only.
     *
     * Does not call BookingService::createBooking() or insert a second booking row.
     * Initiates gateway flow with the stored booking_id; on success, payment is recorded
     * via PaymentGatewayController::handle_successful_payment, webhooks, or recordGatewayPayment
     * — same completion paths as initial checkout.
     */
    private function process_remaining_payment(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            $data = [];
        }
        $payment_gateway = strtolower(trim(sanitize_text_field($data['payment_gateway'] ?? 'pay_later')));

        $session = yatra_get_remaining_session();

        $booking_id = (int) ($session['booking_id'] ?? 0);
        $booking_reference = (string) ($session['booking_reference'] ?? '');
        $currency = (string) ($session['currency'] ?? '');
        $contact_email = (string) ($session['contact_email'] ?? '');
        $contact_first_name = (string) ($session['contact_first_name'] ?? '');
        $contact_last_name = (string) ($session['contact_last_name'] ?? '');
        $trip_id = (int) ($session['trip_id'] ?? 0);
        $trip_title = (string) ($session['trip_title'] ?? '');
        $travel_date = (string) ($session['travel_date'] ?? '');

        if ($booking_id <= 0) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Invalid booking for remaining payment.', 'yatra'),
            ], 400);
        }

        $booking = $this->bookingRepository->find($booking_id);
        if (!$booking) {
            yatra_clear_remaining_session();
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Booking not found.', 'yatra'),
            ], 404);
        }

        if ($booking_reference === '' && !empty($booking->reference)) {
            $booking_reference = (string) $booking->reference;
        }

        // Authoritative balance from DB (do not rely on session alone)
        $remaining_amount = (float) ($booking->amount_due ?? 0);
        if ($remaining_amount <= 0 && isset($booking->total_amount)) {
            $remaining_amount = max(
                0,
                (float) $booking->total_amount - (float) ($booking->amount_paid ?? 0)
            );
        }

        if ($remaining_amount <= 0) {
            yatra_clear_remaining_session();
            return new WP_REST_Response([
                'success' => false,
                'message' => __('This booking is already fully paid.', 'yatra'),
            ], 400);
        }

        // Opened from a payment link: pay the link's amount (re-checked here:
        // still open, never more than the balance). The link is the permission.
        $payment_link_id = (string) ($session['payment_link_id'] ?? '');
        if ($payment_link_id !== '') {
            $link_amount = \Yatra\Services\PaymentLinkService::openAmount($booking, $payment_link_id);
            if ($link_amount === null) {
                yatra_clear_remaining_session();
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('This payment link has already been used, was cancelled or has expired.', 'yatra'),
                ], 400);
            }
            $remaining_amount = $link_amount;
        }

        // Verify user owns this booking
        $current_user = get_current_user_id();
        if ($payment_link_id === '' && $current_user && (int) $booking->user_id !== $current_user) {
            yatra_clear_remaining_session();
            return new WP_REST_Response([
                'success' => false,
                'message' => __('You do not have permission to pay for this booking.', 'yatra'),
            ], 403);
        }

        if ($currency === '') {
            $currency = (string) ($booking->currency ?? SettingsService::getCurrency());
        }

        // Use contact info from session or booking
        $customer_email = $contact_email !== '' ? $contact_email : (string) ($booking->contact_email ?? $booking->customer_email ?? '');
        $customer_name = trim($contact_first_name . ' ' . $contact_last_name);
        if ($customer_name === '') {
            $customer_name = trim(($booking->contact_first_name ?? '') . ' ' . ($booking->contact_last_name ?? ''));
        }

        if ($customer_email === '') {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Email address is required.', 'yatra'),
            ], 400);
        }

        $is_offline_gateway = $this->isOfflineGateway($payment_gateway);

        // Server-side guard: offline gateways (Pay Later, Bank Transfer, etc.) don't
        // actually collect money. Letting them be selected for a remaining-balance
        // payment leaves the booking unpaid while the customer thinks they finished
        // the flow. The frontend already filters them out for this checkout — this
        // catches a tampered client. Filterable so a custom Pay Later that does
        // settle can opt back in.
        $allow_offline_for_remaining = (bool) apply_filters(
            'yatra_remaining_payment_allow_offline_gateway',
            false,
            $payment_gateway,
            $booking
        );
        if ($is_offline_gateway && !$allow_offline_for_remaining) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('This payment method cannot be used to settle a remaining balance. Please choose a card-based gateway.', 'yatra'),
                'data' => [
                    'rejected_gateway' => $payment_gateway,
                    'reason' => 'offline_not_allowed_for_remaining_payment',
                ],
            ], 400);
        }

        // Online gateways: delegate to the same flow as new-booking checkout (PayPal redirect, Stripe intent, etc.).
        // Do not put confirmation URL in redirect_url here — that caused the browser to skip payment entirely.
        if (!$is_offline_gateway && $remaining_amount > 0) {
            // The gateway needs an explicit return URL with the `balance=paid` flag so the
            // confirmation page can show "balance just paid" content. Without setting it
            // here, processPaymentWithGateway() would fall back to a plain confirmation URL
            // and the customer would land on the generic post-booking template.
            $remaining_return_url = add_query_arg(
                'balance',
                'paid',
                $this->getConfirmationUrl($booking_reference)
            );

            $payment_params = array_merge($data, [
                'booking_id' => $booking_id,
                'reference' => $booking_reference,
                'amount' => $remaining_amount,
                'currency' => $currency,
                'customer_email' => $customer_email,
                'customer_name' => $customer_name !== '' ? $customer_name : $customer_email,
                'trip_title' => $trip_title,
                'return_url' => $remaining_return_url,
            ]);

            // A payment link: claim it BEFORE charging (some gateways charge
            // right here), so the payment is matched to this link and a second
            // checkout of the same link elsewhere is refused.
            if ($payment_link_id !== '') {
                if (function_exists('yatra_start_session')) {
                    yatra_start_session();
                }
                $session_key = session_id() ?: wp_hash((string) ($_SERVER['REMOTE_ADDR'] ?? '') . (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
                if (!\Yatra\Services\PaymentLinkService::start($booking_id, $payment_link_id, (string) $session_key)) {
                    return new WP_REST_Response([
                        'success' => false,
                        'message' => __('This payment link is being paid in another window. Please wait a few minutes and try again.', 'yatra'),
                    ], 409);
                }
            }

            $payment_result = $this->processPaymentGateway($payment_gateway, $payment_params);

            if (!empty($payment_result['success'])) {
                // Common identity fields the Stripe.js / PayPal SDK frontend expects on
                // the response. process_remaining_payment is reached without going through
                // the new-booking checkout, so the gateway result alone is missing
                // customer_email / customer_name — re-attach them from the booking we
                // already loaded above. Also overwrite confirmation_url AND redirect_url
                // with the balance-tagged version so the post-payment landing page knows
                // this was a remaining-balance flow.
                //
                // Why both fields: the Stripe.js helper buildConfirmationUrlFromBookingInfo()
                // prefers bookingInfo.redirect_url and only falls back to rebuilding the URL
                // from scratch (without query params) when redirect_url is absent. Without
                // redirect_url being explicitly set here the `?balance=paid` flag would be
                // lost on the final navigation after Stripe success.
                $remaining_identity_fields = [
                    'customer_email' => $customer_email,
                    'customer_name' => $customer_name,
                    'confirmation_url' => $remaining_return_url,
                    'redirect_url' => $remaining_return_url,
                ];

                if (!empty($payment_result['payment_url'])) {
                    return new WP_REST_Response([
                        'success' => true,
                        'message' => __('Redirecting to payment...', 'yatra'),
                        'data' => array_merge([
                            'booking_id' => $booking_id,
                            'reference' => $booking_reference,
                            'payment_url' => $payment_result['payment_url'],
                            'is_remaining_payment' => true,
                        ], $remaining_identity_fields),
                    ]);
                }

                if (!empty($payment_result['requires_action'])) {
                    return new WP_REST_Response([
                        'success' => true,
                        'message' => __('Complete payment...', 'yatra'),
                        'data' => array_merge(
                            [
                                'booking_id' => $booking_id,
                                'reference' => $booking_reference,
                                'is_remaining_payment' => true,
                            ],
                            $payment_result,
                            $remaining_identity_fields
                        ),
                    ]);
                }

                if (!empty($payment_result['redirect_url'])) {
                    return new WP_REST_Response([
                        'success' => true,
                        'message' => __('Payment processed.', 'yatra'),
                        'data' => array_merge([
                            'booking_id' => $booking_id,
                            'reference' => $booking_reference,
                            'redirect_url' => $payment_result['redirect_url'],
                            'is_remaining_payment' => true,
                        ], $remaining_identity_fields),
                    ]);
                }
            }

            $err = $payment_result['message'] ?? $payment_result['error'] ?? __('Payment processing failed. Please try again.', 'yatra');

            return new WP_REST_Response([
                'success' => false,
                'message' => $err,
                'data' => [
                    'payment_error' => true,
                    'booking_id' => $booking_id,
                ],
            ], 400);
        }

        // Offline gateways: no external redirect — confirmation page only.
        // Append `balance=paid` so the confirmation template renders the
        // remaining-payment-specific banner ("balance received, fully paid")
        // instead of the generic "booking confirmed" copy.
        yatra_clear_remaining_session();

        $offline_redirect = add_query_arg(
            'balance',
            'paid',
            $this->getConfirmationUrl($booking_reference)
        );

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Continue to confirmation.', 'yatra'),
            'data' => [
                'booking_id' => $booking_id,
                'reference' => $booking_reference,
                'trip_id' => $trip_id,
                'trip_title' => $trip_title,
                'trip_date' => $travel_date,
                'currency' => $currency,
                'amount' => $remaining_amount,
                'customer_email' => $customer_email,
                'customer_name' => $customer_name,
                'redirect_url' => $offline_redirect,
                'is_remaining_payment' => true,
            ],
        ]);
    }
    
    /**
     * Process payment through the selected gateway
     */
    private function processPaymentGateway(string $gateway, array $params): array
    {
        // Debug logging
        if (defined('WP_DEBUG') && WP_DEBUG) {
            }
        
        // All gateways use the unified gateway system
        return $this->processPaymentWithGateway($gateway, $params);
    }
    
    /**
     * Process payment using the proper gateway system
     */
    private function processPaymentWithGateway(string $gatewayId, array $params): array
    {
        try {
            $registry = \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance();
            $gateway = $registry->get($gatewayId);
            
            if (!$gateway) {
                return ['success' => false, 'message' => "Payment gateway '{$gatewayId}' not found"];
            }

            if (!$gateway->isEnabled()) {
                return [
                    'success' => false,
                    'message' => __('This payment method is not available.', 'yatra'),
                ];
            }

            if (!$gateway->isProperlyConfigured()) {
                return [
                    'success' => false,
                    'message' => GatewayUserMessages::gatewayNotConfigured($gateway),
                ];
            }
            
            // Prepare payment data - pass all params, gateways extract what they need.
            // Default return_url to the configured booking confirmation URL so redirect gateways
            // (e.g. PayPal Advanced, Mollie, Paystack) do not fall back to wrong paths; gateways
            // may still append their own query args on top of this URL.
            $ref = isset($params['reference']) ? trim((string) $params['reference']) : '';
            // Cancel returns must land on the booking-confirmation page (always resolvable);
            // `home_url('/book/?...')` 404s under a custom booking base/page. Use the reference,
            // falling back to the booking id so the confirmation route always has a token.
            $cancelRef = $ref !== '' ? $ref : (string) ($params['booking_id'] ?? '');
            $paymentData = array_merge($params, [
                'description' => $params['trip_title'] ?? '',
                'cancel_url' => add_query_arg('payment', 'cancelled', $this->getConfirmationUrl($cancelRef)),
                'metadata' => [
                    'booking_id' => $params['booking_id'],
                    'reference' => $params['reference'] ?? ''
                ]
            ]);
            if ($ref !== '' && empty($paymentData['return_url'])) {
                $paymentData['return_url'] = $this->getConfirmationUrl($ref);
            }
            
            // Process the payment through the gateway
            $result = $gateway->processPayment($paymentData);
            
            // Debug logging
            if (defined('WP_DEBUG') && WP_DEBUG) {
                }
            
            if ($result['success']) {
                // Save transaction ID for tracking
                if (!empty($result['transaction_id'])) {
                    $this->bookingRepository->updatePaymentSessionId(
                        (int) $params['booking_id'],
                        $result['transaction_id']
                    );
                }
                
                // For gateways that require client-side action (Stripe, Razorpay, etc.)
                // Payment will be recorded after client completes the action
                if (!empty($result['requires_action'])) {
                    return array_merge(['success' => true], $result);
                }
                
                // For gateways that return a redirect URL for external payment (PayPal, eSewa, Khalti)
                // Payment will be recorded on callback/return
                if (!empty($result['redirect_url']) || !empty($result['payment_url'])) {
                    // Check if this is a completed payment with redirect (like Square)
                    // vs pending external payment (like PayPal)
                    $isCompletedPayment = !empty($result['transaction_id']) && 
                        (($result['status'] ?? '') === 'completed' || ($result['status'] ?? '') === 'succeeded');
                    
                    if ($isCompletedPayment) {
                        $this->recordGatewayPayment($params, $result, $gatewayId);
                    }
                    
                    return [
                        'success' => true, 
                        'payment_url' => $result['redirect_url'] ?? $result['payment_url']
                    ];
                }
                
                // For offline gateways or successful direct payments without redirect
                $this->recordOfflinePendingPayment($params, $result, $gatewayId);

                return [
                    'success' => true,
                    'redirect_url' => $this->getConfirmationUrl($params['reference'] ?? '')
                ];
            }
            
            // Log the payment failure for debugging
            if (defined('WP_DEBUG') && WP_DEBUG) {
                }
            
            return [
                'success' => false, 
                'message' => $result['message'] ?? $result['error'] ?? 'Payment processing failed. Please try again.'
            ];
            
        } catch (\Exception $e) {
            // Log the exception for debugging
            return [
                'success' => false, 
                'message' => 'An unexpected error occurred. Please try again or contact support.'
            ];
        }
    }
    
    /**
     * Record payment from gateway result
     * Matches Stripe's completePayment behavior
     */
    /**
     * Record the awaited payment for an offline gateway (bank transfer, cash on
     * arrival, pay later) as a PENDING ledger row.
     *
     * These gateways take no money at checkout, and previously wrote no payment
     * row at all — so when the transfer finally landed there was nothing in the
     * Payments screen for the operator to mark as received. The booking's own
     * fields were the only record, and marking those by hand left the invoice
     * reporting "Payment Pending" with nothing paid.
     *
     * The row is deliberately `pending`: no money has arrived yet, and
     * getTotalPaidForBooking() counts only `completed`, so booking financials and
     * every report are untouched until the operator confirms it.
     */
    private function recordOfflinePendingPayment(array $params, array $result, string $gatewayId): void
    {
        try {
            $bookingId = (int) ($params['booking_id'] ?? 0);
            $amount = (float) ($params['amount'] ?? 0);

            if ($bookingId <= 0 || $amount <= 0) {
                return;
            }

            // Only for gateways that settle out of band. Anything reporting a
            // completed/succeeded status already records its own row.
            $status = strtolower((string) ($result['status'] ?? ''));
            if (!in_array($status, ['', 'pending', 'pending_verification'], true)) {
                return;
            }

            $booking = $this->bookingRepository->find($bookingId);
            if (!$booking || ($booking->payment_status ?? '') === 'paid') {
                return;
            }

            $paymentRepository = new \Yatra\Repositories\PaymentRepository();

            // Idempotency: a retried checkout must not stack up duplicate rows.
            foreach ($paymentRepository->findByBookingId($bookingId) as $existing) {
                if ((string) ($existing->gateway ?? '') === $gatewayId
                    && in_array((string) ($existing->status ?? ''), ['pending', 'completed'], true)
                ) {
                    return;
                }
            }

            $paymentRepository->create([
                'booking_id' => $bookingId,
                'amount' => $amount,
                'currency' => $params['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
                'gateway' => $gatewayId,
                'status' => 'pending',
                'customer_id' => !empty($booking->customer_id) ? (int) $booking->customer_id : null,
                'notes' => __('Awaiting payment — mark as completed once received.', 'yatra'),
                'created_at' => current_time('mysql'),
            ]);
        } catch (\Throwable $e) {
            // Never break a successful checkout over a bookkeeping row.
            \Yatra\Utils\Logger::warning('Could not record pending offline payment', [
                'booking_id' => $params['booking_id'] ?? 0,
                'gateway' => $gatewayId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function recordGatewayPayment(array $params, array $result, string $gatewayId): void
    {
        global $wpdb;
        
        try {
            $bookingId = (int) $params['booking_id'];
            $amount = (float) ($params['amount'] ?? 0);
            $currency = $params['currency'] ?? 'USD';
            $transactionId = $result['transaction_id'] ?? '';

            // Get booking
            $booking = $this->bookingRepository->find($bookingId);
            if (!$booking) {
                return;
            }

            // Already settled in full — never apply another charge to it. A fresh
            // booking is never already paid, so in practice this only guards a
            // stray/duplicate completion call (with a different transaction id)
            // against over-applying the ledger.
            if (($booking->payment_status ?? '') === 'paid') {
                return;
            }

            $paymentRepository = new \Yatra\Repositories\PaymentRepository();

            // Idempotency guard: skip if this gateway transaction is already
            // recorded for this booking. Prevents duplicate ledger rows when a
            // payment is submitted twice (the gateway uses a fresh idempotency
            // key per call, so it won't dedupe a true retry). Mirrors
            // PaymentGatewayController::handle_successful_payment().
            if ($transactionId !== '') {
                $existing = $paymentRepository->findByTransactionId($transactionId);
                if ($existing && (int) ($existing->booking_id ?? 0) === $bookingId) {
                    return;
                }
            }

            // One payment for several bookings: keep this booking's part.
            $shares = \Yatra\Services\PaymentAllocationService::allocate($bookingId, $amount);
            $amount = $shares[$bookingId];

            // Record the payment
            $paymentRepository->create([
                'booking_id' => $bookingId,
                'amount' => $amount,
                'currency' => $currency,
                'gateway' => $gatewayId,
                'transaction_id' => $transactionId,
                'status' => 'completed',
                'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                'created_at' => current_time('mysql'),
            ]);

            // Update the booking ledger + status. The synchronous gateways
            // (Square, Authorize.Net) reach this generic path but previously left
            // the booking at pending/pending — only the payment row was written.
            // This now matches handle_successful_payment(): accumulate amount_paid,
            // recompute amount_due, set payment_status (paid vs partial), and
            // confirm the booking only when "Auto-Confirm Bookings" is on
            // (consistent with every gateway).
            $newAmountPaid = (float) ($booking->amount_paid ?? 0) + $amount;
            $newAmountDue = max(0.0, (float) ($booking->total_amount ?? 0) - $newAmountPaid);
            $paymentStatus = $newAmountDue > 0.0 ? 'partial' : 'paid';
            $previousStatus = (string) ($booking->status ?? 'pending');

            // Only auto-confirm when "Auto-Confirm Bookings" is on; otherwise the
            // booking stays pending for the operator to confirm manually,
            // regardless of a successful (full or partial) payment.
            $shouldConfirm = \yatra_should_confirm_booking_on_payment($newAmountDue <= 0.0, $bookingId);

            $bookingUpdate = [
                'amount_paid' => $newAmountPaid,
                'amount_due' => $newAmountDue,
                'payment_status' => $paymentStatus,
            ];
            if ($shouldConfirm) {
                $bookingUpdate['status'] = 'confirmed';
            }
            $this->bookingRepository->update($bookingId, $bookingUpdate);

            if ($shouldConfirm && function_exists('yatra_trigger_booking_confirmed')) {
                \yatra_trigger_booking_confirmed($bookingId, $previousStatus, true);
            }

            \Yatra\Services\PaymentAllocationService::creditOthers($shares, $bookingId, $gatewayId, (string) $transactionId, (string) $currency);

            // Fire payment completed action
            do_action('yatra_payment_completed', [
                'booking_id' => $bookingId,
                'transaction_id' => $transactionId,
                'amount' => $amount,
                'currency' => $currency,
                'gateway' => $gatewayId,
            ]);
        } catch (\Throwable $e) {
            // Best-effort: the charge is already recorded; a confirmation-page
            // reload / status reconciliation can recover if this update fails.
        }
    }
    
    /**
     * Process PayPal payment
     */
    private function processPayPalPayment(array $params, array $config, bool $is_test): array
    {
        $client_id = $config['client_id'] ?? '';
        $client_secret = $config['client_secret'] ?? '';
        
        if (empty($client_id) || empty($client_secret)) {
            return ['success' => false, 'message' => 'PayPal credentials not configured'];
        }
        
        $base_url = $is_test ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
        
        try {
            // Get access token
            $auth_response = wp_remote_post($base_url . '/v1/oauth2/token', [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret),
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => 'grant_type=client_credentials',
            ]);
            
            if (is_wp_error($auth_response)) {
                return ['success' => false, 'message' => $auth_response->get_error_message()];
            }
            
            $auth_body = json_decode(wp_remote_retrieve_body($auth_response), true);
            $access_token = $auth_body['access_token'] ?? '';
            
            if (empty($access_token)) {
                return ['success' => false, 'message' => 'Failed to get PayPal access token'];
            }
            
            // Create order
            $order_response = wp_remote_post($base_url . '/v2/checkout/orders', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'intent' => 'CAPTURE',
                    'purchase_units' => [[
                        'reference_id' => $params['reference'],
                        'amount' => [
                            'currency_code' => $params['currency'],
                            'value' => number_format($params['amount'], 2, '.', ''),
                        ],
                        'description' => $params['trip_title'],
                    ]],
                    'application_context' => [
                        'return_url' => add_query_arg('payment', 'success', $this->getConfirmationUrl($params['reference'])),
                        'cancel_url' => add_query_arg('payment', 'cancelled', $this->getConfirmationUrl($params['reference'])),
                    ],
                ]),
            ]);
            
            if (is_wp_error($order_response)) {
                return ['success' => false, 'message' => $order_response->get_error_message()];
            }
            
            $order_body = json_decode(wp_remote_retrieve_body($order_response), true);
            
            // Find approval link
            foreach ($order_body['links'] ?? [] as $link) {
                if ($link['rel'] === 'approve') {
                    // Save order ID for capture later
                    $this->bookingRepository->updatePaymentSessionId(
                        (int) $params['booking_id'],
                        $order_body['id'] ?? ''
                    );

                    return ['success' => true, 'payment_url' => $link['href']];
                }
            }
            
            return ['success' => false, 'message' => 'Failed to create PayPal order'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    /**
     * Process Razorpay payment
     */
    private function processRazorpayPayment(array $params, array $config, bool $is_test): array
    {
        $key_id = $config['api_key'] ?? '';
        $key_secret = $config['api_secret'] ?? '';
        
        if (empty($key_id) || empty($key_secret)) {
            return ['success' => false, 'message' => 'Razorpay credentials not configured'];
        }
        
        try {
            // Create Razorpay order
            $response = wp_remote_post('https://api.razorpay.com/v1/orders', [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($key_id . ':' . $key_secret),
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'amount' => (int) ($params['amount'] * 100), // Amount in paise
                    'currency' => $params['currency'],
                    'receipt' => $params['reference'],
                    'notes' => [
                        'booking_id' => $params['booking_id'],
                        'trip' => $params['trip_title'],
                    ],
                ]),
            ]);
            
            if (is_wp_error($response)) {
                return ['success' => false, 'message' => $response->get_error_message()];
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            
            if (!empty($body['id'])) {
                // Save order ID
                $this->bookingRepository->updatePaymentSessionId(
                    (int) $params['booking_id'],
                    $body['id']
                );

                // Razorpay requires client-side integration, return data for JS
                // Store order details and redirect to a payment page
                $payment_url = add_query_arg([
                    'razorpay_order' => $body['id'],
                    'booking_ref' => $params['reference'],
                    'key' => $key_id,
                    'amount' => (int) ($params['amount'] * 100),
                    'currency' => $params['currency'],
                    'name' => get_bloginfo('name'),
                    'description' => $params['trip_title'],
                    'email' => $params['customer_email'],
                ], home_url('/yatra-payment/razorpay/'));
                
                return ['success' => true, 'payment_url' => $payment_url];
            }
            
            return ['success' => false, 'message' => $body['error']['description'] ?? 'Failed to create Razorpay order'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    /**
     * Process eSewa payment
     */
    private function processEsewaPayment(array $params, array $config, bool $is_test): array
    {
        $merchant_id = $config['merchant_id'] ?? '';
        
        if (empty($merchant_id)) {
            return ['success' => false, 'message' => 'eSewa merchant ID not configured'];
        }
        
        $base_url = $is_test ? 'https://uat.esewa.com.np/epay/main' : 'https://esewa.com.np/epay/main';
        
        // eSewa uses form redirect, build URL with parameters
        $payment_url = add_query_arg([
            'amt' => $params['amount'],
            'psc' => 0,
            'pdc' => 0,
            'txAmt' => 0,
            'tAmt' => $params['amount'],
            'pid' => $params['reference'],
            'scd' => $merchant_id,
            'su' => add_query_arg(
                ['payment' => 'success', 'gateway' => 'esewa'],
                $this->getConfirmationUrl($params['reference'])
            ),
            'fu' => add_query_arg(
                ['payment' => 'failed', 'gateway' => 'esewa'],
                $this->getConfirmationUrl($params['reference'])
            ),
        ], $base_url);
        
        return ['success' => true, 'payment_url' => $payment_url];
    }
    
    /**
     * Process Khalti payment
     */
    private function processKhaltiPayment(array $params, array $config, bool $is_test): array
    {
        $secret_key = $config['api_secret'] ?? '';
        
        if (empty($secret_key)) {
            return ['success' => false, 'message' => 'Khalti secret key not configured'];
        }
        
        $base_url = $is_test ? 'https://a.khalti.com/api/v2/epayment/initiate/' : 'https://khalti.com/api/v2/epayment/initiate/';
        
        try {
            $response = wp_remote_post($base_url, [
                'headers' => [
                    'Authorization' => 'Key ' . $secret_key,
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'return_url' => add_query_arg(
                        ['payment' => 'success', 'gateway' => 'khalti'],
                        $this->getConfirmationUrl($params['reference'])
                    ),
                    'website_url' => home_url(),
                    'amount' => (int) ($params['amount'] * 100), // Amount in paisa
                    'purchase_order_id' => $params['reference'],
                    'purchase_order_name' => $params['trip_title'],
                    'customer_info' => [
                        'name' => $params['customer_name'],
                        'email' => $params['customer_email'],
                    ],
                ]),
            ]);
            
            if (is_wp_error($response)) {
                return ['success' => false, 'message' => $response->get_error_message()];
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            
            if (!empty($body['payment_url'])) {
                // Save pidx for verification
                $this->bookingRepository->updatePaymentSessionId(
                    (int) $params['booking_id'],
                    $body['pidx'] ?? ''
                );

                return ['success' => true, 'payment_url' => $body['payment_url']];
            }
            
            return ['success' => false, 'message' => $body['detail'] ?? 'Failed to initiate Khalti payment'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    /**
     * Process Authorize.net payment
     */
    private function processAuthorizeNetPayment(array $params, array $config, bool $is_test): array
    {
        // Authorize.net typically requires hosted payment page or client-side integration
        // Return URL for hosted payment page setup
        return [
            'success' => true, 
            'payment_url' => add_query_arg([
                'booking_ref' => $params['reference'],
                'amount' => $params['amount'],
                'gateway' => 'authorize_net',
            ], home_url('/yatra-payment/authorize-net/'))
        ];
    }

    /**
     * '' when every traveller with a date of birth fits the trip's age limits
     * on the travel date, else a message for the customer.
     *
     * @since 3.3.0
     * @param object|null $trip
     */
    public static function travellerAgeError($trip, array $travellers, string $travelDate): string
    {
        if (!is_object($trip)) {
            return '';
        }
        $min = isset($trip->age_min) && is_numeric($trip->age_min) ? (int) $trip->age_min : 0;
        $max = isset($trip->age_max) && is_numeric($trip->age_max) ? (int) $trip->age_max : 0;
        /**
         * Whether checkout refuses travellers outside the trip's age limits.
         *
         * @since 3.3.0
         */
        if (($min <= 0 && $max <= 0) || !apply_filters('yatra_enforce_trip_age_limits', true, $trip)) {
            return '';
        }
        try {
            $on = $travelDate !== '' ? new \DateTimeImmutable(substr($travelDate, 0, 10)) : new \DateTimeImmutable(current_time('Y-m-d'));
        } catch (\Throwable $e) {
            $on = new \DateTimeImmutable(current_time('Y-m-d'));
        }
        foreach (array_values($travellers) as $i => $traveller) {
            $dob = is_array($traveller) ? trim((string) ($traveller['date_of_birth'] ?? '')) : '';
            if ($dob === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
                continue;
            }
            $born = \DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
            if (!$born || $born > $on) {
                continue;
            }
            $age = (int) $born->diff($on)->y;
            if (($min > 0 && $age < $min) || ($max > 0 && $age > $max)) {
                $limits = $min > 0 && $max > 0
                    ? sprintf(/* translators: 1: minimum age, 2: maximum age */ __('ages %1$d to %2$d', 'yatra'), $min, $max)
                    : ($min > 0
                        ? sprintf(/* translators: %d: minimum age */ __('age %d and over', 'yatra'), $min)
                        : sprintf(/* translators: %d: maximum age */ __('age %d and under', 'yatra'), $max));
                return sprintf(
                    /* translators: 1: traveller number, 2: their age on the travel date, 3: the trip's age limits */
                    __('Traveller %1$d will be %2$d on the travel date, and this trip is for %3$s. Please check the date of birth.', 'yatra'),
                    $i + 1,
                    $age,
                    $limits
                );
            }
        }

        return '';
    }

    /**
     * Get client IP address
     */
    private function getClientIp(): string
    {
        $ip_keys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR'];
        
        foreach ($ip_keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = sanitize_text_field($_SERVER[$key]);
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return '0.0.0.0';
    }

    /**
     * Send booking confirmation email
     */
    private function sendBookingConfirmationEmail(int $booking_id, string $reference, object $trip, array $data): void
    {
        $contact = $data['contact'] ?? [];
        $travelers = $data['travelers'] ?? [];
        $travel_date = $data['travel_date'] ?? '';
        $total_amount = $data['total_amount'] ?? 0;
        $amount_due = $data['amount_due'] ?? 0;
        $payment_method = $data['payment_method'] ?? 'full';
        $payment_gateway = $data['payment_gateway'] ?? 'pay_later';
        $booking_status = $data['booking_status'] ?? 'pending';
        // Cancellation copy in the email now comes from the trip's
        // own cancellation_policy field (set per-trip on the Trip
        // editor), not from removed global settings. Falls back to
        // empty so the paragraph is silently omitted when the trip
        // doesn't have a policy set.
        $trip_cancellation_policy = isset($trip->cancellation_policy)
            ? wp_strip_all_tags((string) $trip->cancellation_policy)
            : '';
        $expiry_datetime = $data['expiry_datetime'] ?? null;
        
        $customer_email = $contact['email'] ?? '';
        $customer_name = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
        
        if (empty($customer_email)) {
            return;
        }
        
        // Format prices using global currency settings
        $formatted_total = yatra_format_price($total_amount);
        $formatted_due = yatra_format_price($amount_due);

        $intro_paragraph = $booking_status === 'confirmed'
            ? __('Thank you for your booking! Your reservation has been confirmed.', 'yatra')
            : __('Thank you for your booking! Your reservation has been received and is pending confirmation.', 'yatra');
        if ($booking_status === 'pending' && $expiry_datetime) {
            $intro_paragraph .= ' ' . sprintf(
                /* translators: %s: payment expiry date and time (formatted). */
                __('Please complete your payment before %s to avoid automatic cancellation.', 'yatra'),
                mysql2date(get_option('date_format') . ' ' . get_option('time_format'), (string) $expiry_datetime)
            );
        }

        ob_start();
        ?>
        <div style="background:#f3f4f6;padding:20px;border-radius:8px;margin:16px 0;">
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Booking reference', 'yatra'); ?>:</strong> <?php echo esc_html($reference); ?></p>
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Trip', 'yatra'); ?>:</strong> <?php echo esc_html($trip->title); ?></p>
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Travel date', 'yatra'); ?>:</strong> <?php echo esc_html(mysql2date(get_option('date_format'), (string) $travel_date)); ?></p>
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Duration', 'yatra'); ?>:</strong> <?php /* translators: 1: number of days, 2: number of nights. */
echo esc_html(yatra_format_duration((int) $trip->duration_days, (int) $trip->duration_nights, (int) ($trip->duration_hours ?? 0))); ?></p>
            <p style="margin:0;"><strong><?php esc_html_e('Travelers', 'yatra'); ?>:</strong> <?php echo esc_html((string) count($travelers)); ?></p>
            <?php
            // The customer's checkout choices (3.3): pickup point, accommodation, travel insurance.
            $email_pickup = class_exists('\\Yatra\\Services\\PickupPointService') ? \Yatra\Services\PickupPointService::forBooking($booking_id) : null;
            $email_choices = class_exists('\\Yatra\\Services\\CheckoutChoiceService') ? \Yatra\Services\CheckoutChoiceService::forBooking($booking_id) : ['accommodation' => null, 'travel_insurance' => null];
            if ($email_pickup !== null) : ?>
                <p style="margin:8px 0 0;"><strong><?php esc_html_e('Pickup point', 'yatra'); ?>:</strong> <?php echo esc_html(\Yatra\Services\PickupPointService::label($email_pickup)); ?><?php echo $email_pickup['details'] !== '' ? ' — ' . esc_html($email_pickup['details']) : ''; ?></p>
            <?php endif; ?>
            <?php if ($email_choices['accommodation'] !== null) : ?>
                <p style="margin:8px 0 0;"><strong><?php esc_html_e('Accommodation', 'yatra'); ?>:</strong> <?php echo esc_html($email_choices['accommodation']['name']); ?></p>
            <?php endif; ?>
            <?php if ($email_choices['travel_insurance'] !== null) : ?>
                <p style="margin:8px 0 0;"><strong><?php echo esc_html($email_choices['travel_insurance']['title'] !== '' ? $email_choices['travel_insurance']['title'] : __('Travel insurance', 'yatra')); ?>:</strong> <?php echo esc_html(\Yatra\Services\CheckoutChoiceService::insuranceLabel($email_choices['travel_insurance'])); ?></p>
            <?php endif; ?>
        </div>
        <h3 style="font-size:16px;"><?php esc_html_e('Payment details', 'yatra'); ?></h3>
        <p><?php /* translators: %s: total amount (formatted). */
echo esc_html(sprintf(__('Total: %s', 'yatra'), $formatted_total)); ?></p>
        <?php if ($payment_method === 'deposit') : ?>
            <p><?php /* translators: 1: amount due now (formatted), 2: remaining amount (formatted). */
echo esc_html(sprintf(__('Payment type: Deposit — due now %1$s, remaining %2$s', 'yatra'), $formatted_due, yatra_format_price($total_amount - $amount_due))); ?></p>
        <?php elseif ($payment_method === 'partial') : ?>
            <p><?php /* translators: 1: amount due now (formatted), 2: remaining amount (formatted). */
echo esc_html(sprintf(__('Payment type: Partial — due now %1$s, remaining %2$s', 'yatra'), $formatted_due, yatra_format_price($total_amount - $amount_due))); ?></p>
        <?php elseif (!in_array($payment_gateway, ['pay_later', 'bank_transfer', 'cheque'], true) && !yatra_is_deferred_payment_gateway((string) $payment_gateway)) : ?>
            <?php // Pay Later / Bank Transfer: nothing is paid yet; the lines below say how to pay. ?>
            <p><?php esc_html_e('Payment type: Full payment', 'yatra'); ?></p>
        <?php endif; ?>
        <?php if ($payment_gateway === 'pay_later') : ?>
            <p><?php esc_html_e('Pay later — please contact us to arrange payment.', 'yatra'); ?></p>
        <?php elseif (in_array($payment_gateway, ['bank_transfer', 'cheque'], true)) : ?>
            <?php
            // The account to pay into, from the Bank Transfer gateway's
            // settings (the same details the invoice and confirmation page
            // show). The email used to promise them "separately", and nothing
            // ever sent them. Cheque (3.3): where to send it.
            $bank_instructions = apply_filters('yatra_invoice_payment_instructions', [], (object) [
                'payment_gateway' => (string) $payment_gateway,
                'id' => $booking_id,
                'reference' => $reference,
                'amount_due' => $amount_due,
                // The booking's own currency, so only the accounts for it are listed.
                'currency' => (string) (($data['currency'] ?? '') ?: ($GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT currency FROM ' . \Yatra\Database\Tables\BookingsTable::getTableName() . ' WHERE id = %d', $booking_id)) ?: '')),
            ]);
            ?>
            <?php if (is_array($bank_instructions) && !empty($bank_instructions['rows'])) : ?>
                <h3 style="font-size:16px;"><?php echo esc_html((string) ($bank_instructions['title'] ?? __('Bank Transfer Details', 'yatra'))); ?></h3>
                <div style="background:#f3f4f6;padding:16px 20px;border-radius:8px;margin:0 0 16px;">
                    <?php foreach ((array) $bank_instructions['rows'] as $bank_row) : ?>
                        <p style="margin:0 0 6px;"><strong><?php echo esc_html(rtrim((string) ($bank_row['label'] ?? ''), ':')); ?>:</strong> <?php echo nl2br(esc_html((string) ($bank_row['value'] ?? ''))); ?></p>
                    <?php endforeach; ?>
                    <?php if (!empty($bank_instructions['note'])) : ?>
                        <p style="margin:10px 0 0;"><?php echo esc_html((string) $bank_instructions['note']); ?></p>
                    <?php endif; ?>
                </div>
            <?php else : ?>
                <p><?php echo $payment_gateway === 'cheque'
                    ? esc_html__('Cheque — we will send you the details.', 'yatra')
                    : esc_html__('Bank transfer — you will receive bank details separately.', 'yatra'); ?></p>
            <?php endif; ?>
        <?php elseif (yatra_is_deferred_payment_gateway((string) $payment_gateway)) : ?>
            <?php
            $deferred_instructions = apply_filters('yatra_invoice_payment_instructions', [], (object) [
                'payment_gateway' => (string) $payment_gateway,
                'id' => $booking_id,
                'reference' => $reference,
                'amount_due' => $amount_due,
            ]);
            ?>
            <?php if (is_array($deferred_instructions) && !empty($deferred_instructions['note'])) : ?>
                <p><?php echo esc_html((string) $deferred_instructions['note']); ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <h3 style="font-size:16px;"><?php esc_html_e('Travelers', 'yatra'); ?></h3>
        <ul style="padding-left:20px;">
            <?php foreach ($travelers as $i => $traveler) : ?>
                <?php
                $traveler_name = trim(($traveler['first_name'] ?? '') . ' ' . ($traveler['last_name'] ?? ''));
                ?>
                <li><?php /* translators: 1: traveler number (1-based), 2: traveler full name. */
echo esc_html(sprintf(__('Traveler %1$d: %2$s', 'yatra'), $i + 1, $traveler_name ?: '—')); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php
        // Cancellation policy paragraph now sources from the trip's
        // per-trip cancellation_policy field (set on the Trip
        // editor). The previous version used global cancellation
        // settings that were display-only — they appeared here but
        // never enforced a real cancellation cutoff. We've removed
        // those settings; if the trip itself doesn't define a
        // policy, the whole section is silently omitted so the
        // email isn't padded with empty headings.
        if ($trip_cancellation_policy !== '') {
            ?>
            <h3 style="font-size:16px;"><?php esc_html_e('Cancellation policy', 'yatra'); ?></h3>
            <p><?php echo esc_html($trip_cancellation_policy); ?></p>
            <?php
        }
        ?>
        <h3 style="font-size:16px;"><?php esc_html_e('What’s next?', 'yatra'); ?></h3>
        <ol style="padding-left:20px;">
            <?php
            // This line used to promise "a detailed trip itinerary within 24-48
            // hours". Nothing sends one: the booking, its itinerary and any
            // balance due are in My Account, so point the customer there
            // instead of leaving them waiting for an email.
            ?>
            <li>
                <?php
                if (!is_user_logged_in()) {
                    // A guest has no account to look in.
                    esc_html_e('Keep this email: it has your booking reference and details. Reply to it if you need anything.', 'yatra');
                } else
                printf(
                    /* translators: %s: link labelled "My Account" pointing to the customer account page (HTML <a> wrapped). */
                    esc_html__('Your booking details, trip itinerary and any balance due are in %s.', 'yatra'),
                    '<a href="' . esc_url(home_url('/' . \Yatra\Services\SettingsService::getAccountBase())) . '">'
                        . esc_html__('My Account', 'yatra') . '</a>'
                );
                ?>
            </li>
            <li><?php esc_html_e('Our team will contact you to confirm any special requirements.', 'yatra'); ?></li>
            <li><?php esc_html_e('Please ensure travel documents meet entry requirements for your destination.', 'yatra'); ?></li>
        </ol>
        <p><?php esc_html_e('If you have any questions, contact us anytime.', 'yatra'); ?></p>
        <p><a href="<?php echo esc_url(home_url('/')); ?>"><?php echo esc_html(home_url('/')); ?></a></p>
        <?php
        $details_html = ob_get_clean();

        // Seed from the canonical booking variables FIRST so every dynamic
        // merge tag — {{contact_*}} / {{emergency_*}} custom fields,
        // {{traveler_custom_fields_html}}, {{balance_due}}, payment/schedule
        // tags, etc. — resolves on this offline / pay-later path exactly like
        // the online-gateway path (BookingService::sendBookingConfirmationEmail).
        // Previously this method hand-built only ~18 core keys, so an operator
        // who customised the Booking Confirmation template with a custom-field
        // variable saw it render empty on offline bookings. The hand-built keys
        // below (the self-rendered details_html, intro, footer) intentionally
        // take precedence via array_merge ordering.
        $base_vars = [];
        $saved_booking = $this->bookingRepository->find($booking_id);
        if ($saved_booking) {
            $base_vars = TransactionalEmailTemplateService::variablesFromBooking($saved_booking);
        }

        $vars = array_merge($base_vars, [
            'customer_name' => $customer_name,
            'customer_first_name' => (string) ($contact['first_name'] ?? ''),
            'customer_last_name' => (string) ($contact['last_name'] ?? ''),
            'customer_email' => $customer_email,
            'customer_phone' => (string) ($contact['phone'] ?? ''),
            'booking_reference' => $reference,
            'booking_id' => (string) $booking_id,
            'trip_name' => (string) $trip->title,
            'trip_url' => home_url('/' . SettingsService::getTripBase() . '/' . rawurlencode((string) ($trip->slug ?? '')) . '/'),
            'travel_date' => (string) mysql2date(get_option('date_format'), (string) $travel_date),
            'travelers_count' => (string) count($travelers),
            'total_amount_formatted' => $formatted_total,
            'amount_due_formatted' => $formatted_due,
            'currency' => SettingsService::getCurrency(),
            'intro_paragraph' => $intro_paragraph,
            'details_html' => $details_html,
            'details_html_only' => '1',
            /* translators: %s: site name. */
            'footer_note' => sprintf(__('— %s', 'yatra'), get_bloginfo('name')),
            'transactional_context' => 'booking_created',
        ]);

        TransactionalEmailTemplateService::sendIfEnabled(
            TransactionalEmailTemplateService::TYPE_BOOKING_CONFIRMATION,
            $customer_email,
            $vars
        );

        // Admin new-booking email is sent from NotificationService (yatra_booking_created) using
        // Email → Templates → Admin: New booking, to avoid duplicate messages.
    }

    /**
     * Apply coupon code to booking session
     */
    public function apply_coupon(WP_REST_Request $request): WP_REST_Response
    {
        yatra_start_session();

        $data = $request->get_json_params() ?? [];

        // M-2: restore CSRF protection stripped by public_permission_callback.
        if (($blocked = $this->guardPublicBookingMutation($request, $data)) !== null) {
            return $blocked;
        }

        $code = isset($data['code']) ? strtoupper(sanitize_text_field($data['code'])) : '';

        if (empty($code)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Please enter a coupon code.', 'yatra'),
            ], 400);
        }

        // Get current session — with token-rehydration fallback for REST
        // contexts where PHPSESSID isn't propagated (same shape as the
        // service-toggle / summary endpoints). Also writes back to $_SESSION
        // so the subsequent `yatra_set_booking_session()` persists alongside
        // the existing transient.
        $session = yatra_get_booking_session();
        if (empty($session) || empty($session['trip_id'])) {
            $token = null;
            if (!empty($data['booking_token']) && is_string($data['booking_token'])) {
                $token = sanitize_text_field((string) $data['booking_token']);
            } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
                $token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
            }
            if ($token) {
                $transient_data = get_transient($token);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $session = $transient_data;
                    $_SESSION['yatra_booking'] = $session;
                    $_SESSION['yatra_booking_token'] = $token;
                }
            }
        }
        if (empty($session) || empty($session['trip_id'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('No active booking session found.', 'yatra'),
            ], 400);
        }
        
        // Use DiscountService to calculate coupon discount
        $discountService = new \Yatra\Services\DiscountService();
        $total_amount = $this->calculateSessionTotal($session);
        $trip_id = (int) $session['trip_id'];
        $travelers_count = (int) ($session['travelers'] ?? 1);
        $traveler_counts = $session['traveler_counts'] ?? [];
        
        $coupon_result = $discountService->calculateCouponDiscount(
            $code,
            $total_amount,
            $trip_id,
            $travelers_count,
            $traveler_counts
        );
        
        // Check if discount was calculated (validation passed)
        if ($coupon_result['calculated_amount'] <= 0) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('This coupon is not valid for your booking.', 'yatra'),
            ], 400);
        }
        
        $discount_amount = $coupon_result['calculated_amount'];
        

        // Store coupon in session (use the original $code variable, not from result)
        $session['coupon'] = [
            'code' => $code,  // Use the actual code that was validated
            'type' => $coupon_result['type'],
            'amount' => $coupon_result['amount'],
            'discount_amount' => $discount_amount,
            'label' => $coupon_result['label'],
        ];
        $session['timestamp'] = time();
        
        yatra_set_booking_session($session);
        

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Coupon applied successfully!', 'yatra'),
            'data' => [
                'code' => $code,
                'type' => $coupon_result['type'],
                'discount_amount' => $discount_amount,
                'discount_formatted' => yatra_format_price($discount_amount),
                'new_total' => $total_amount - $discount_amount,
                'new_total_formatted' => yatra_format_price($total_amount - $discount_amount),
            ],
        ]);
    }

    /**
     * Verify a guest's booking email via magic-link token.
     *
     * Flow:
     *   1. Validate the HMAC token (forgery, expiry, email-binding).
     *   2. Look up the booking; confirm it's in `pending_verification`.
     *   3. Flip status to `pending` (or `confirmed` when auto-confirm
     *      pay-later is enabled for this site) and fire the standard
     *      yatra_booking_status_changed action so inventory + email
     *      automations resume normally.
     *   4. 302 redirect the browser to a continuation URL:
     *        - If amount_due > 0: back to the booking page for the
     *          payment step the customer skipped earlier.
     *        - If amount_due == 0 / auto-confirm: to the booking
     *          confirmation/thank-you page.
     *   5. On any failure, render a friendly HTML page (not JSON) so
     *      the customer sees readable text in their browser tab.
     *
     * @return WP_REST_Response|WP_Error|void
     */
    public function verify_email(WP_REST_Request $request)
    {
        $token = (string) $request->get_param('token');
        $bookingRepo = new \Yatra\Repositories\BookingRepository();

        // First decode just to extract the booking id (for the
        // expectedEmail lookup). Verify() is called again below
        // with the actual email so the email-binding check runs.
        $partsPreview = explode('.', $token);
        $bookingIdGuess = (\count($partsPreview) >= 1 && ctype_digit($partsPreview[0]))
            ? (int) $partsPreview[0]
            : 0;
        $booking = $bookingIdGuess > 0 ? $bookingRepo->find($bookingIdGuess) : null;
        $expectedEmail = $booking ? (string) ($booking->contact_email ?? '') : '';

        $result = \Yatra\Services\GuestVerificationTokenService::verify($token, $expectedEmail);

        if (!$result['ok']) {
            $this->renderVerifyEmailErrorPage((string) ($result['reason'] ?? 'invalid'));
        }
        if ($booking === null) {
            $this->renderVerifyEmailErrorPage('booking_not_found');
        }

        // The link proves the booking email. An account with that email that is
        // still waiting for its own verification is verified when it made this
        // booking, otherwise its own verification link is sent (also when the
        // link is clicked again after the booking was verified).
        $accountState = AuthController::settleAccountForProvenEmail(
            (string) ($booking->contact_email ?? ''),
            (int) ($booking->user_id ?? 0)
        );

        // Re-entrant: if the booking has already been verified, show the
        // same success page (idempotent) — pre-3.0.5 silently redirected
        // and the customer was left wondering whether anything happened.
        $currentStatus = (string) ($booking->status ?? '');
        $alreadyVerified = $currentStatus !== 'pending_verification';

        if (!$alreadyVerified) {
            // Flip status to 'pending' so downstream hooks (inventory /
            // notification automations) see fresh data, then fire
            // yatra_booking_created so the listeners we deferred at
            // creation time (admin "new booking" notification + Pro
            // email-automation booking.created fan-out) run now — i.e.
            // *after* the customer has proven the email is theirs.
            $bookingRepo->updateStatus((int) $booking->id, 'pending');
            do_action('yatra_booking_email_verified', (int) $booking->id);

            // Re-fetch so the post-verification action receives the
            // booking row with the new status, then fire the deferred
            // booking-created action. See BookingService::createBooking()
            // for the matching skip-on-pending-verification branch.
            $verifiedBooking = $bookingRepo->find((int) $booking->id);
            if (is_object($verifiedBooking)) {
                do_action(
                    \Yatra\Hooks\TelemetryHookNames::BOOKING_CREATED,
                    (int) $verifiedBooking->id,
                    $verifiedBooking
                );
            }

            // Guest email-verification defers the customer booking-confirmation
            // email: the checkout flow returns at the verification gate, before
            // its send-site (~line 2465), so the confirmation is never sent for a
            // verified guest booking. Send it now that the email is proven and the
            // booking is live — gated by the same `booking_confirmation` option the
            // checkout paths use. Only in this fresh-verify branch, so a re-clicked
            // link never re-sends. TYPE_BOOKING_CONFIRMATION is skipped by the Pro
            // booking.created fan-out, so this is the single source of the email.
            // A verified guest whose online payment is still outstanding is in the
            // same position as the checkout paths above: they have a reference and
            // have paid nothing. Honour the operator's choice here too, but only
            // when a payment really is pending — a pay-later or zero-balance
            // booking has nothing to wait for and must still get its email.
            $verifiedPaymentPending = !$this->isOfflineGateway((string) ($booking->payment_gateway ?? ''))
                && (float) ($booking->amount_due ?? 0) > 0;

            if ((bool) \Yatra\Services\SettingsService::get('booking_confirmation', true)
                && (!$verifiedPaymentPending || $this->shouldEmailWhilePaymentPending())
            ) {
                try {
                    (new \Yatra\Services\BookingService())->sendNewBookingTransactionalConfirmation((int) $booking->id);
                } catch (\Throwable $e) {
                    // A mail failure must never break the customer's "verified" page.
                    Logger::error('Post-verification booking confirmation email failed', [
                        'booking_id' => (int) $booking->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->renderVerifyEmailSuccessPage(
            (int) $booking->id,
            (string) ($booking->reference ?? ''),
            $alreadyVerified,
            $accountState === 'link_sent'
        );
    }

    /**
     * Friendly HTML error page rendered when a verification link
     * is invalid / expired / tampered with. Avoids JSON in the
     * customer's browser tab (terrible UX). Reasons map to clear
     * messages so customers know what to do next.
     *
     * Emits raw HTML and exits. We can't return WP_REST_Response with an
     * HTML body because the REST server JSON-encodes the response data
     * regardless of the Content-Type header on the response object —
     * the customer would see `"<!doctype..."` (a JSON string) in their
     * browser tab. Echoing + exiting short-circuits the REST pipeline.
     *
     * @return never
     */
    private function renderVerifyEmailErrorPage(string $reason): void
    {
        $messages = [
            'expired' => __('This verification link has expired. Please make a new booking — we keep the link valid for 48 hours.', 'yatra'),
            'invalid_signature' => __('This verification link is invalid or has been tampered with. Please make a new booking.', 'yatra'),
            'malformed_token' => __('This verification link is malformed. Please make a new booking.', 'yatra'),
            'email_changed' => __('The email on this booking has changed since the link was sent. Please contact support.', 'yatra'),
            'booking_not_found' => __('We could not find a booking for this verification link. Please make a new booking.', 'yatra'),
        ];
        $message = $messages[$reason] ?? __('This verification link is no longer valid.', 'yatra');

        $brandName = function_exists('yatra_get_brand_name') ? yatra_get_brand_name() : 'Yatra';
        $html = sprintf(
            '<!doctype html><html lang="%1$s"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>%2$s</title>'
                . '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f9fafb;margin:0;padding:40px 20px;color:#111827}'
                . '.box{max-width:480px;margin:60px auto;background:#fff;border-radius:12px;padding:32px;box-shadow:0 1px 3px rgba(0,0,0,.1);text-align:center}'
                . 'h1{font-size:20px;margin:0 0 12px}p{color:#4b5563;line-height:1.6;margin:0 0 20px}'
                . 'a{display:inline-block;background:#2563eb;color:#fff;padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:600}</style></head>'
                . '<body><div class="box"><h1>%3$s</h1><p>%4$s</p><a href="%5$s">%6$s</a></div></body></html>',
            esc_attr(get_locale()),
            esc_html__('Verification link issue', 'yatra'),
            esc_html__('Verification link issue', 'yatra'),
            esc_html($message),
            esc_url(home_url('/')),
            esc_html(sprintf(/* translators: %s: brand name */ __('Return to %s', 'yatra'), $brandName))
        );

        if (!headers_sent()) {
            status_header(200);
            nocache_headers();
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo $html;
        exit;
    }

    /**
     * Build the booking continuation URL (post-verification destination).
     *
     * If the site has a Yatra Bookings page, route through that with the
     * booking reference; otherwise fall back to the trip URL. Filterable
     * via `yatra_guest_verification_continuation_url` so integrations can
     * route to a custom thank-you page.
     */
    private function continuationUrl(int $bookingId, string $reference): string
    {
        return (string) apply_filters(
            'yatra_guest_verification_continuation_url',
            add_query_arg(
                ['booking_id' => $bookingId, 'verified' => '1'],
                home_url('/' . \Yatra\Services\SettingsService::getBookingBase() . '/')
            ),
            $bookingId,
            $reference
        );
    }

    /**
     * Friendly HTML success page rendered after the guest clicks the
     * email-verification magic link.
     *
     * Pre-3.0.5 this endpoint silently 302-redirected to the booking page,
     * which made guests believe nothing had happened — there was no visible
     * "verified" feedback before they landed on the next step. This page
     * gives them an unambiguous confirmation, the booking reference, and
     * three explicit CTAs:
     *   - Continue to booking (primary, continuation URL)
     *   - My Account (when logged in)  /  Sign in (when not)
     *   - Go to homepage (fallback)
     *
     * Idempotent: when the booking was already verified (re-click on the
     * same link), the heading + copy switch to the "already verified"
     * variant but the CTAs stay the same.
     *
     * Emits raw HTML and exits — same reasoning as
     * {@see self::renderVerifyEmailErrorPage()}: WP_REST_Response
     * JSON-encodes string bodies, so the customer would see
     * `"<!doctype..."` in their tab instead of the rendered page.
     *
     * @return never
     */
    private function renderVerifyEmailSuccessPage(int $bookingId, string $reference, bool $alreadyVerified, bool $accountLinkSent = false): void
    {
        // Booking is already persisted at this point and (for a fresh verify)
        // the status flip + booking-created fan-out have just fired. The
        // verified UI's primary action is therefore "View your booking
        // confirmation" — NOT "Continue Booking", which mislabelled the
        // booking as still in-progress and confused customers into thinking
        // they needed to re-submit the form.
        $confirmationUrl = function_exists('yatra_get_booking_confirmation_url')
            ? yatra_get_booking_confirmation_url($reference)
            : $this->continuationUrl($bookingId, $reference);

        // Account / login URL — prefer Yatra's account page when present,
        // fall back to wp_login_url() so the page never points nowhere.
        $accountBase = \Yatra\Services\SettingsService::getAccountBase();
        $accountUrl = $accountBase !== ''
            ? home_url('/' . trim($accountBase, '/') . '/')
            : home_url('/');
        $isLoggedIn = function_exists('is_user_logged_in') && is_user_logged_in();
        $secondaryUrl = $isLoggedIn ? $accountUrl : wp_login_url($confirmationUrl);
        $secondaryLabel = $isLoggedIn
            ? __('Go to My Account', 'yatra')
            : __('Sign in', 'yatra');

        // Logged-in customers always get "Go to My Account". A guest is only
        // offered "Sign in" when an account is genuinely part of the flow —
        // registration is enabled AND guest checkout is not the operating mode.
        // This is a guest email-verification page (guest checkout is normally
        // on), so with guest checkout enabled OR registration disabled there is
        // no account to sign into; the CTA is hidden rather than dangling to a
        // login the guest can't use.
        $registrationEnabled = \Yatra\Services\SettingsService::isEnabled('customer_registration');
        $guestCheckoutEnabled = \Yatra\Services\SettingsService::isEnabled('allow_guest_checkout');
        $showSecondaryCta = $isLoggedIn || ($registrationEnabled && !$guestCheckoutEnabled);
        $secondaryCta = $showSecondaryCta
            ? '<a class="btn btn-secondary" href="' . esc_url($secondaryUrl) . '">' . esc_html($secondaryLabel) . '</a>'
            : '';

        $heading = $alreadyVerified
            ? __('Email Already Verified', 'yatra')
            : __('Email Verified', 'yatra');
        $message = $alreadyVerified
            ? __('Your booking email is already verified. You can view your booking confirmation, head to your account, or return to the homepage.', 'yatra')
            : __('Thanks! Your booking email has been verified and your booking is confirmed. View the full confirmation below.', 'yatra');
        if ($accountLinkSent) {
            $message .= ' ' . __('Your account with this email still needs its own verification: we have emailed you a link to activate it.', 'yatra');
        }

        $primaryLabel = __('View Booking Confirmation', 'yatra');
        $homeLabel = __('Go to Homepage', 'yatra');
        $referenceLabel = __('Booking reference', 'yatra');
        $brandName = function_exists('yatra_get_brand_name') ? yatra_get_brand_name() : 'Yatra';

        $referenceLine = $reference !== ''
            ? sprintf(
                '<div class="ref"><span class="ref-label">%s</span><code>%s</code></div>',
                esc_html($referenceLabel),
                esc_html($reference)
            )
            : '';

        // Inline-only styling so the page renders correctly regardless of
        // theme stylesheet load order (REST → wp_die/raw HTML response).
        $html = sprintf(
            '<!doctype html><html lang="%1$s"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>%2$s · %3$s</title>'
                . '<style>'
                . 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f9fafb;margin:0;padding:40px 20px;color:#111827}'
                . '.box{max-width:520px;margin:60px auto;background:#fff;border-radius:12px;padding:36px 32px;box-shadow:0 1px 3px rgba(0,0,0,.1);text-align:center}'
                . '.tick{display:inline-flex;align-items:center;justify-content:center;width:72px;height:72px;border-radius:50%%;background:#d1fae5;margin:0 auto 20px}'
                . 'h1{font-size:24px;margin:0 0 12px;color:#065f46}'
                . 'p{color:#4b5563;line-height:1.6;margin:0 0 24px}'
                . '.ref{display:inline-flex;align-items:center;gap:8px;background:#f3f4f6;border-radius:6px;padding:8px 12px;margin:0 0 24px}'
                . '.ref-label{font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.04em}'
                . '.ref code{font-weight:600;color:#111827}'
                . '.actions{display:flex;flex-direction:column;gap:10px;margin-top:8px}'
                . '.btn{display:inline-block;padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:600;text-align:center}'
                . '.btn-primary{background:#059669;color:#fff}'
                . '.btn-primary:hover{background:#047857}'
                . '.btn-secondary{background:#fff;color:#1f2937;border:1px solid #d1d5db}'
                . '.btn-secondary:hover{background:#f9fafb}'
                . '.btn-tertiary{color:#4b5563;padding:8px 12px;font-weight:500}'
                . '</style></head>'
                . '<body><div class="box">'
                . '<div class="tick" aria-hidden="true">'
                . '<svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">'
                . '<polyline points="20 6 9 17 4 12"></polyline></svg>'
                . '</div>'
                . '<h1>%2$s</h1>'
                . '<p>%4$s</p>'
                . '%5$s'
                . '<div class="actions">'
                . '<a class="btn btn-primary" href="%6$s">%7$s</a>'
                . '%8$s'
                . '<a class="btn btn-tertiary" href="%10$s">%11$s</a>'
                . '</div>'
                . '</div></body></html>',
            esc_attr(get_locale()),
            esc_html($heading),
            esc_html($brandName),
            esc_html($message),
            $referenceLine,
            esc_url($confirmationUrl),
            esc_html($primaryLabel),
            // %8 is the fully-built secondary CTA (or '' when hidden — see
            // $showSecondaryCta above). %9 is intentionally empty to keep the
            // positional args aligned with %10/%11.
            $secondaryCta,
            '',
            esc_url(home_url('/')),
            esc_html($homeLabel)
        );

        if (!headers_sent()) {
            status_header(200);
            nocache_headers();
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo $html;
        exit;
    }

    /**
     * Calculate booking summary and return HTML for dynamic updates
     * Called via AJAX when traveler count, date, or coupon changes
     */
    public function calculate_summary(WP_REST_Request $request): WP_REST_Response
    {
        yatra_start_session();
        $session = yatra_get_booking_session();
        $data = $request->get_json_params() ?? [];

        // M-2: restore CSRF protection stripped by public_permission_callback.
        if (($blocked = $this->guardPublicBookingMutation($request, $data)) !== null) {
            return $blocked;
        }

        // Same REST-context session-rehydration fallback as set_session() /
        // create_booking(): when PHPSESSID isn't propagated to the REST API
        // scope, look up the transient by `booking_token` (from request body
        // first, then ?booking_token=) so the partial summary refresh
        // doesn't 400. Without this, every service-toggle re-render fails
        // because trip_id resolves to 0.
        //
        // We also write the rehydrated session into $_SESSION so that the
        // downstream buildPricingHtml() — which calls yatra_get_booking_session()
        // again — sees the same data and doesn't fall back to its
        // "Pricing information not available" branch.
        if (empty($session) || empty($session['trip_id'])) {
            $token = null;
            if (!empty($data['booking_token']) && is_string($data['booking_token'])) {
                $token = sanitize_text_field((string) $data['booking_token']);
            } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
                $token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
            }
            if ($token) {
                $transient_data = get_transient($token);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $session = $transient_data;
                    $_SESSION['yatra_booking'] = $session;
                    $_SESSION['yatra_booking_token'] = $token;
                }
            }
        }

        // Get trip_id from session (required)
        $trip_id = (int) ($session['trip_id'] ?? 0);
        
        // Get traveler_counts from REQUEST (for dynamic updates) or fallback to session
        $traveler_counts = $data['traveler_counts'] ?? ($session['traveler_counts'] ?? []);
        
        // Get other data from request or session
        $travel_date = sanitize_text_field($data['travel_date'] ?? ($session['travel_date'] ?? ''));
        $departure_time = sanitize_text_field($data['departure_time'] ?? ($session['departure_time'] ?? ''));
        $availability_id = $data['availability_id'] ?? ($session['availability_id'] ?? null);
        $pricing_type_from_request = sanitize_text_field($data['pricing_type'] ?? ($session['pricing_type'] ?? ''));
        $payment_method = strtolower(trim(sanitize_text_field($data['payment_method'] ?? ($session['payment_method'] ?? 'full'))));
        if ($payment_method === '') {
            $payment_method = 'full';
        }
        $selected_service_ids_from_request = $data['additional_services'] ?? ($session['additional_services'] ?? null);
        
        // IMPORTANT: Always read coupon from SESSION (not request) to maintain applied discount
        $coupon_code = isset($session['coupon']['code']) ? sanitize_text_field($session['coupon']['code']) : '';
        

        if (empty($trip_id)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('No active booking session found.', 'yatra'),
            ], 400);
        }
        
        // Get trip data
        $trip = $this->tripRepository->findPublished($trip_id);
        if (!$trip) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Trip not found.', 'yatra'),
            ], 404);
        }
        
        // Ensure pricing fields are properly set
        $trip->original_price = (float) ($trip->original_price ?? 0);
        $trip->discounted_price = !empty($trip->discounted_price) ? (float) $trip->discounted_price : 0;
        $trip->sale_price = !empty($trip->sale_price) ? (float) $trip->sale_price : 0;

        yatra_start_session();
        $existing_session = yatra_get_booking_session();

        global $wpdb;

        $availability = null;
        if (!empty($travel_date)) {
            // Use the same resolver as the single-trip UI so rule slots, manual dates,
            // and flexible defaults all return a consistent object shape.
            try {
                $resolver = new \Yatra\Services\AvailabilityResolutionService();
                $availability = $resolver->resolveAvailabilityForDate(
                    $trip_id,
                    $travel_date,
                    $departure_time !== '' ? $departure_time : null
                );
            } catch (\Throwable $e) {
                $availability = null;
            }
        } elseif (!empty($availability_id) && is_numeric($availability_id)) {
            // Back-compat: allow summary by numeric availability_id only.
            $availability = $this->availabilityService->getById((int) $availability_id);
        }
        
        // Resolve pricing type and price_types via centralized TripPricingService
        $resolved_pricing_type = !empty($pricing_type_from_request)
            ? $pricing_type_from_request
            : \Yatra\Services\TripPricingService::resolvePricingType($trip);
        
        $price_types = [];
        
        // First priority: availability price_types (already includes trip fallback from AvailabilityResolutionService)
        if ($availability && !empty($availability->price_types)) {
            $avail_pts = is_string($availability->price_types)
                ? (json_decode($availability->price_types, true) ?: [])
                : $availability->price_types;
            if (!empty($avail_pts) && is_array($avail_pts)) {
                $price_types = array_map(function ($pt) { return (object) $pt; }, $avail_pts);
            }
        }
        // Second priority: trip's price_types via centralized normalizer
        if (empty($price_types)) {
            $normalized = \Yatra\Services\TripPricingService::resolvePriceTypes($trip);
            if (!empty($normalized)) {
                $price_types = array_map(function ($pt) { return (object) $pt; }, $normalized);
            }
        }
        // Auto-detect traveler_based if price_types are present
        if (!empty($price_types)) {
            $resolved_pricing_type = 'traveler_based';
        }

        // Resolve pricing_mode / group-size limits authoritatively from the
        // TravelerCategory so the summary breakdown treats a per-group category
        // as a flat charge. No-op for per-person categories.
        if (!empty($price_types)) {
            $price_types = \Yatra\Services\TripPricingService::applyCategoryPricingMeta($price_types);
        }

        // Enrich availability price_types with category labels if missing
        if (!empty($price_types)) {
            $missing_label_category_ids = [];
            foreach ($price_types as $pt) {
                $pt = (object) $pt;
                if (empty($pt->category_label) && !empty($pt->category_id)) {
                    $missing_label_category_ids[] = (int) $pt->category_id;
                }
            }

            $missing_label_category_ids = array_values(array_unique(array_filter($missing_label_category_ids)));
            if (!empty($missing_label_category_ids)) {
                // Use AvailabilityService to get traveler categories
                $cats = $this->availabilityService->getTravelerCategories($missing_label_category_ids);

                $catIndex = [];
                foreach ($cats as $cat) {
                    $catIndex[(int) $cat->id] = $cat;
                }

                foreach ($price_types as &$pt) {
                    $pt = (object) $pt;
                    $catId = !empty($pt->category_id) ? (int) $pt->category_id : null;
                    if ($catId && isset($catIndex[$catId])) {
                        $cat = $catIndex[$catId];
                        if (empty($pt->category_label)) {
                            $pt->category_label = $cat->label;
                        }
                        if (empty($pt->category_slug)) {
                            $pt->category_slug = $cat->slug;
                        }
                        if (!isset($pt->age_min)) {
                            $pt->age_min = $cat->age_min ? (int) $cat->age_min : null;
                        }
                        if (!isset($pt->age_max)) {
                            $pt->age_max = $cat->age_max ? (int) $cat->age_max : null;
                        }
                    }
                }
                unset($pt);
            }
        }

        foreach ($price_types as $pt) {
            $pt->effective_price = $pt->effective_price ?? \Yatra\Services\TripPricingService::resolveCategoryEffectivePrice((array) $pt);
        }

        if (apply_filters('yatra_dynamic_pricing_enabled', false)) {
            $spots_remaining = $availability ? (int) ($availability->spots_remaining ?? null) : null;

            foreach ($price_types as $pt) {
                if (!isset($pt->effective_price)) {
                    continue;
                }
                $price_before = $pt->effective_price;
                $pt_orig = (float) ($pt->original_price ?? 0);
                $pt->effective_price = apply_filters('yatra_trip_display_price', (float) $pt->effective_price, $trip_id, [
                    'departure_date' => $travel_date ?: null,
                    'spots_remaining' => $spots_remaining,
                    'availability_id' => $availability_id,
                    'price_type_id' => $pt->id ?? ($pt->price_type_id ?? null),
                    'original_price' => $pt_orig > 0 ? $pt_orig : (float) $price_before,
                    'discounted_price' => (float) $price_before,
                ]);
                }
        }

        $is_traveler_based = $resolved_pricing_type === 'traveler_based' && !empty($price_types);

        // Base trip price via centralized TripPricingService (single source of truth)
        $base_trip_price = \Yatra\Services\TripPricingService::resolveRegularCurrentPrice($trip);
        
        // Override with availability pricing if available
        if ($availability) {
            $avail_price = !empty($availability->discounted_price) && (float) $availability->discounted_price > 0
                ? (float) $availability->discounted_price
                : (!empty($availability->original_price) && (float) $availability->original_price > 0
                    ? (float) $availability->original_price : 0);
            if ($avail_price > 0) {
                $base_trip_price = $avail_price;
            }
        }

        // Apply dynamic pricing filter (Pro DynamicPricingModule hooks here)
        if (apply_filters('yatra_dynamic_pricing_enabled', false)) {
            $list_for_dp = (float) ($trip->original_price ?? 0);
            if ($availability) {
                $ao = (float) ($availability->original_price ?? 0);
                if ($ao > 0) {
                    $list_for_dp = $ao;
                }
            }
            $pre_dp_effective = (float) $base_trip_price;
            $base_trip_price = apply_filters('yatra_booking_trip_price', $base_trip_price, $trip_id, [
                'departure_date' => $travel_date,
                'spots_remaining' => $availability ? (int) ($availability->spots_remaining ?? null) : null,
                'availability_id' => $availability_id,
                'original_price' => $list_for_dp > 0 ? $list_for_dp : $pre_dp_effective,
                'discounted_price' => $pre_dp_effective,
            ]);
        }
        
        // Calculate subtotals per category
        $category_breakdown = [];
        $subtotal = 0;
        $total_travelers = 0;
        $normalized_traveler_counts = [];
        if (!empty($traveler_counts) && is_array($traveler_counts)) {
            foreach ($traveler_counts as $k => $v) {
                $key = is_numeric($k) ? (int) $k : (string) $k;
                $normalized_traveler_counts[$key] = (int) $v;
            }
        }
        
        if ($is_traveler_based && !empty($normalized_traveler_counts)) {
            foreach ($price_types as $pt) {
                $category_id = $pt->category_id;
                $count = (int) ($normalized_traveler_counts[(int) $category_id] ?? ($normalized_traveler_counts[(string) $category_id] ?? 0));
                if ($count > 0) {
                    // Single source of truth for the line amount (per-person ×
                    // count, flat per-group, or per-block group pricing).
                    $pt_pricing_mode = $pt->pricing_mode ?? 'per_person';
                    $category_subtotal = \Yatra\Services\TripPricingService::categoryLineSubtotal($pt, $count, (float) $pt->effective_price);
                    $category_breakdown[] = [
                        'category_id' => $category_id,
                        'label' => $pt->category_label ?? __('Traveler', 'yatra'),
                        'count' => $count,
                        'price' => (float) $pt->effective_price,
                        'subtotal' => $category_subtotal,
                        'pricing_mode' => $pt_pricing_mode,
                        // Carry the group-size knobs so the reconciliation pass
                        // below can re-derive the same per-block/flat subtotal.
                        'max_pax' => isset($pt->max_pax) && $pt->max_pax !== null && $pt->max_pax !== '' ? (int) $pt->max_pax : null,
                        'group_overflow' => $pt->group_overflow ?? 'block',
                    ];
                    $subtotal += $category_subtotal;
                    $total_travelers += $count;
                }
            }
        } else {
            // Regular pricing
            $total_travelers = array_sum(array_map('intval', $normalized_traveler_counts));
            // If traveler_counts is empty, fallback to session 'travelers' count
            if ($total_travelers < 1) {
                $total_travelers = !empty($session['travelers']) ? (int) $session['travelers'] : 1;
            }
            $price_per_person = $base_trip_price;
            $subtotal = $price_per_person * $total_travelers;
            
        }
        
        // Calculate group discount
        $discountService = new \Yatra\Services\DiscountService();
        $travelerCountsForDiscount = [];
        if ($is_traveler_based) {
            foreach ($normalized_traveler_counts as $k => $v) {
                if (is_numeric($k)) {
                    $travelerCountsForDiscount[(int) $k] = (int) $v;
                }
            }
        }
        if (empty($travelerCountsForDiscount)) {
            $travelerCountsForDiscount['default'] = $total_travelers;
        }

        $priceTypesForDiscount = [];
        if ($is_traveler_based) {
            foreach ($price_types as $pt) {
                $pt = (array) $pt;
                // Keep pricing_mode / max_pax / group_overflow so the group
                // discount base honours flat and per-block group pricing
                // (not just category_id + effective_price).
                $pt['effective_price'] = $pt['effective_price'] ?? \Yatra\Services\TripPricingService::resolveCategoryEffectivePrice($pt);
                $priceTypesForDiscount[] = $pt;
            }
        } else {
            $priceTypesForDiscount[] = [
                'category_id' => 'default',
                'effective_price' => $base_trip_price,
            ];
        }

        $group_discount = $discountService->calculateGroupDiscount($trip_id, $travelerCountsForDiscount, $priceTypesForDiscount);
        $group_discount_amount = $group_discount['amount'] ?? 0;
        $group_discount_label = $group_discount['label'] ?? __('Group Discount', 'yatra');
        $group_discount_code = $group_discount['code'] ?? null;
        
        // Calculate coupon discount using DiscountService
        $coupon_discount_amount = 0;
        $coupon_discount_label = '';
        $coupon_error = '';
        
        if (!empty($coupon_code)) {
            $discountService = new \Yatra\Services\DiscountService();
            $subtotal_after_group = $subtotal - $group_discount_amount;
            
            $coupon_result = $discountService->calculateCouponDiscount(
                $coupon_code,
                $subtotal_after_group,
                $trip_id,
                $total_travelers,
                $is_traveler_based ? $normalized_traveler_counts : []
            );
            
            if ($coupon_result['calculated_amount'] > 0) {
                $coupon_discount_amount = $coupon_result['calculated_amount'];
                $coupon_discount_label = $coupon_result['label'];
            } else {
                $coupon_error = __('This coupon is not valid for your booking.', 'yatra');
            }
        }
        
        // Use CalculationService for on-demand pricing calculation
        $calculationService = new CalculationService();

        // The selected-service ids the customer just submitted live in
        // `$selected_service_ids_from_request` (line ~2635). The previous
        // version of this method initialised a fresh `$additional_services
        // = []` here and passed that empty list into calculateFromSession
        // — which made the Pro AdditionalServicesModule's
        // `addServicesToSubtotal` hook bail out at its `empty($selectedServiceIds)`
        // guard, so every AJAX summary refresh wiped services out of the
        // Trip Subtotal even though the sidebar still rendered the rows.
        // Pass the real selected ids instead so CalculationService →
        // Pro filter chain folds them into `$subtotal` correctly.
        $additional_services = is_array($selected_service_ids_from_request)
            ? array_values(array_map('intval', $selected_service_ids_from_request))
            : [];

        // Create session-like data structure for calculation (trip data fetched from database)
        $session_like_data = [
            'trip_id' => $trip_id,
            'travelers' => $total_travelers,
            'traveler_counts' => $traveler_counts,
            'travel_date' => $travel_date,
            'departure_time' => $departure_time,
            'additional_services' => $additional_services
        ];
        // Accommodation option / travel insurance answer (3.3): what the form
        // shows now, else what the session holds.
        foreach (['accommodation', 'travel_insurance'] as $choiceKey) {
            if (is_array($data) && array_key_exists($choiceKey, $data)) {
                $session_like_data[$choiceKey] = $choiceKey === 'accommodation'
                    ? (is_scalar($data[$choiceKey]) ? sanitize_key((string) $data[$choiceKey]) : '')
                    : \Yatra\Services\CheckoutChoiceService::insuranceAnswer(is_scalar($data[$choiceKey]) || is_bool($data[$choiceKey]) ? $data[$choiceKey] : null);
            } elseif (is_array($session) && array_key_exists($choiceKey, $session)) {
                $session_like_data[$choiceKey] = $session[$choiceKey];
            }
        }
        
        // Apply filter for pro plugins to modify summary calculation parameters
        $calculation_params = apply_filters('yatra_summary_calculation_params', [
            'session_data' => $session_like_data,
            'coupon_code' => $coupon_code,
            'payment_method' => $payment_method,
        ]);
        
        $pricing = $calculationService->calculateFromSession(
            $calculation_params['session_data'],
            $calculation_params['coupon_code'],
            $calculation_params['payment_method']
        );

        $total_amount = $pricing['final_total'];
        $amount_due = $pricing['amount_due'];
        $tax_calculation = $pricing['tax_calculation'];
        $total_tax_amount = $pricing['tax_calculation']['total_tax_amount'];
        $tax_inclusive = $pricing['tax_calculation']['tax_inclusive'];
        $tax_breakdown = $pricing['tax_calculation']['tax_breakdown'];

        // ── Reconcile per-category display prices with CalculationService ─
        //
        // The $category_breakdown computed above (~line 3358) used a SEPARATE
        // DP filter pass (~line 3290) that's gated on yatra_dynamic_pricing_enabled.
        // In certain AJAX-recompute contexts (e.g. switching payment_method)
        // that loop could miss DP — for example when a stored availability
        // row's price_types already had a pre-DP effective_price baked in,
        // or when a date-sensitive DP rule didn't fire because the request
        // didn't carry the same departure_date context.
        //
        // CalculationService is the single source of truth for booking math;
        // it already computed the correct post-DP per-category prices and
        // returned them as `category_prices_post_dp` (keyed by string
        // category_id). Reconcile the display breakdown against that map so
        // "Adult x 8 ($131.12 x 8)" can never disagree with the Trip
        // Subtotal the rest of the page is built from.
        if (!empty($category_breakdown) && !empty($pricing['category_prices_post_dp']) && is_array($pricing['category_prices_post_dp'])) {
            $catPricesPostDp = $pricing['category_prices_post_dp'];
            $reconciledSubtotal = 0.0;
            foreach ($category_breakdown as &$cat) {
                $cid = isset($cat['category_id']) ? (string) $cat['category_id'] : '';
                if ($cid !== '' && array_key_exists($cid, $catPricesPostDp)) {
                    $authoritativePrice = (float) $catPricesPostDp[$cid];
                    $count = (int) ($cat['count'] ?? 0);
                    $cat['price'] = $authoritativePrice;
                    // Re-derive the line amount from the authoritative post-DP
                    // price using the same rule as the charge (flat per-group,
                    // per-block, or per-person × count).
                    $cat['subtotal'] = \Yatra\Services\TripPricingService::categoryLineSubtotal($cat, $count, $authoritativePrice);
                }
                $reconciledSubtotal += (float) ($cat['subtotal'] ?? 0);
            }
            unset($cat);
            // Keep the top-level $subtotal in sync with the reconciled
            // breakdown so any downstream renderers that read it (instead
            // of $pricing['base_amount']) still see consistent numbers.
            if ($reconciledSubtotal > 0) {
                $subtotal = $reconciledSubtotal;
            }
        }
        
        /**
         * Filter: Get additional services for this trip
         * Allows premium modules to add extra services to the booking summary
         * 
         * @param array $services Empty array by default
         * @param int $trip_id The trip ID
         * @param int $total_travelers Total number of travelers
         * @param array $traveler_counts Traveler counts by category
         * @param string $travel_date The travel date
         * @since 3.0.0
         */
        $additional_services = apply_filters('yatra_booking_additional_services', [], $trip_id, $total_travelers, $traveler_counts, $travel_date);
        
        // Get selected services from request (priority) or session
        // If request has additional_services, use that; otherwise fall back to session
        if ($selected_service_ids_from_request !== null) {
            $selected_service_ids = $selected_service_ids_from_request;
        } else {
            $selected_service_ids = isset($existing_session['additional_services']) && is_array($existing_session['additional_services'])
                ? array_map('intval', $existing_session['additional_services'])
                : [];
        }
        
        // Mark which services are selected and calculate their price based on price_per
        $duration_days = (int) ($trip->duration_days ?? 1);
        $default_services_total = 0.0;
        foreach ($additional_services as &$service) {
            $serviceId = (int) $service['id'];
            $isInRequest = in_array($serviceId, $selected_service_ids, true);
            $isRequired = !empty($service['is_required']);
            $isIncluded = !empty($service['is_included']);
            $service['selected'] = $isInRequest || $isRequired || $isIncluded;
            
            // Calculate the price based on price_per (person, day, booking)
            $basePrice = (float) ($service['price'] ?? 0);
            $pricePer = $service['price_per'] ?? 'person';
            
            switch ($pricePer) {
                case 'person':
                    $service['calculated_price'] = $basePrice * $total_travelers;
                    break;
                case 'day':
                    $service['calculated_price'] = $basePrice * max(1, $duration_days);
                    break;
                case 'booking':
                default:
                    $service['calculated_price'] = $basePrice;
                    break;
            }

            if (!empty($service['selected']) && empty($service['is_included'])) {
                $default_services_total += (float) $service['calculated_price'];
            }
        }
        unset($service);
        
        /**
         * Filter: Calculate additional services total
         * Allows premium modules to add services cost to the booking total
         * 
         * @param float $services_total The services total (0 by default)
         * @param array $additional_services The services with 'selected' flag
         * @param int $trip_id The trip ID
         * @param int $total_travelers Total number of travelers
         * @param int $duration_days Trip duration in days
         * @since 3.0.0
         */
        $services_total = apply_filters('yatra_booking_services_total', (float) $default_services_total, $additional_services, $trip_id, $total_travelers, (int) ($trip->duration_days ?? 1));
        
        // Get itinerary costs (separate from additional services)
        $itinerary_costs = apply_filters('yatra_booking_itinerary_costs', [], $trip_id, $total_travelers, $traveler_counts, $travel_date);
        $itinerary_costs_total = 0.0;
        
        foreach ($itinerary_costs as $cost) {
            $basePrice = (float) ($cost['price'] ?? 0);
            $pricePer = $cost['price_per'] ?? 'person';
            
            switch ($pricePer) {
                case 'person':
                    $calculatedPrice = $basePrice * $total_travelers;
                    break;
                case 'day':
                    $calculatedPrice = $basePrice * $duration_days;
                    break;
                case 'booking':
                default:
                    $calculatedPrice = $basePrice;
                    break;
            }
            
            $itinerary_costs_total += $calculatedPrice;
        }
        
        // Note: CalculationService already includes itinerary costs in final_total
        // No need to add itinerary_costs_total again - it's already included in $total_amount
        
        // Calculate due amount based on payment method.
        //
        // Flow: compute a sensible default using the *percentage* filters (which
        // Pro can already override per-trip via trip.deposit_percentage), then
        // hand off to `yatra_calculate_amount_due` so Pro can apply absolute
        // overrides too (e.g. trip.deposit_amount as a fixed cap). Doing both
        // keeps the math consistent with CalculationService::calculatePaymentAmounts().
        // Tour start → Pro can force full payment when the tour is within the
        // balance-due window (tour-anchored scheduled payments).
        $context = ['trip_id' => $trip_id, 'travel_date' => (string) ($travel_date ?? '')];
        $flexible_payments_enabled = apply_filters('yatra_flexible_payments_enabled', false);
        $deposit_percentage = (int) apply_filters('yatra_deposit_percentage', 20, $context);
        $partial_percentage = (int) apply_filters('yatra_partial_payment_percentage', 30, $context);

        $amount_due = $total_amount;
        if ($payment_method === 'deposit') {
            $amount_due = $total_amount * ($deposit_percentage / 100);
        } elseif ($payment_method === 'partial') {
            $amount_due = $total_amount * ($partial_percentage / 100);
        }

        $amount_due = (float) apply_filters(
            'yatra_calculate_amount_due',
            $amount_due,
            $total_amount,
            $payment_method,
            $context
        );

        Logger::debug('Yatra booking summary: payment method and amount due', [
            'context' => 'booking_summary_rest',
            'trip_id' => $trip_id,
            'flexible_payments_enabled' => $flexible_payments_enabled,
            'payment_method' => $payment_method,
            'total_amount' => round($total_amount, 4),
            'amount_due' => round($amount_due, 4),
            'deposit_percentage' => $deposit_percentage,
            'partial_percentage' => $partial_percentage,
        ]);
        
        // A group-size price tier (3.3) sets the per-person price inside the
        // calculation; show that price, not the trip's list price.
        if (!$is_traveler_based && isset($pricing['unit_price']) && \Yatra\Services\GroupPriceTierService::tierFor((int) $trip_id, (int) $total_travelers) !== null) {
            $price_per_person = (float) $pricing['unit_price'];
        }

        // Lines the price calculation adds itself (booking fee, private trip,
        // accommodation, travel insurance — 3.3): they are in the total, so
        // they must be in the refreshed breakdown too, as on the first render.
        $summary_services = is_array($additional_services) ? $additional_services : [];
        foreach ((array) ($pricing['additional_services'] ?? []) as $pricing_row) {
            if (is_array($pricing_row) && isset($pricing_row['id']) && is_numeric($pricing_row['id']) && (int) $pricing_row['id'] < 0 && !empty($pricing_row['selected'])) {
                $summary_services[] = $pricing_row;
            }
        }

        // Build pricing HTML for the summary section (using CalculationService data)
        $pricing_html = $this->buildPricingHtml([
            'is_traveler_based' => $is_traveler_based,
            'category_breakdown' => $category_breakdown,
            'price_per_person' => $price_per_person ?? $base_trip_price,
            'total_travelers' => $total_travelers,
            'gross_total' => $pricing['gross_total'] ?? $pricing['base_amount'],
            'subtotal' => $pricing['gross_total'] ?? $pricing['base_amount'],
            'taxable_amount' => $pricing['taxable_amount'] ?? 0,
            'group_discount_amount' => $pricing['group_discount']['amount'] ?? 0,
            'group_discount_label' => $pricing['group_discount']['label'] ?? '',
            'coupon_discount_amount' => $pricing['coupon_discount']['calculated_amount'] ?? 0,
            'coupon_discount_label' => $pricing['coupon_discount']['label'] ?? '',
            'coupon_code' => $pricing['coupon_discount']['code'] ?? '',
            'additional_services' => $summary_services,
            'services_total' => $services_total,
            'itinerary_costs' => $itinerary_costs,
            'itinerary_costs_total' => $itinerary_costs_total,
            'total_amount' => $total_amount,
            'amount_due' => $amount_due,
            'payment_method' => $payment_method,
            'deposit_percentage' => $deposit_percentage,
            'partial_percentage' => $partial_percentage,
            // Tax variables from centralized calculation
            'enable_tax' => $pricing['tax_calculation']['enable_tax'],
            'tax_breakdown' => $pricing['tax_calculation']['tax_breakdown'],
            'total_tax_amount' => $pricing['tax_calculation']['total_tax_amount'],
            'tax_inclusive' => $pricing['tax_calculation']['tax_inclusive'],
            // Dynamic-pricing data — without these, the AJAX-refreshed summary
            // would never carry the DP line items even though CalculationService
            // produces them on every recalculation.
            'dynamic_pricing' => $pricing['dynamic_pricing'] ?? null,
            'unit_price_before_dp' => $pricing['unit_price_before_dp'] ?? null,
            'dp_total_adjustment' => $pricing['dp_total_adjustment'] ?? 0,
            // Authoritative post-DP per-category map. Checkout::getCategoryBreakdown
            // prefers this over the session's $pt->effective_price (which can be
            // pre-DP after a stored availability row's price_types come in
            // pre-baked), so forwarding it here is what keeps the AJAX-rendered
            // "Adult x N ($X x N)" row in sync with the actual Trip Subtotal.
            'category_prices_post_dp' => $pricing['category_prices_post_dp'] ?? [],
            // Currency for consistent formatting
            'currency' => $pricing['currency'] ?? \Yatra\Services\SettingsService::getCurrency(),
        ]);
        
        // Build response
        return new WP_REST_Response([
            'success' => true,
            'data' => [
                'is_traveler_based' => $is_traveler_based,
                'category_breakdown' => $category_breakdown,
                'subtotal' => round($subtotal, 2),
                'subtotal_formatted' => yatra_format_price($subtotal),
                'total_travelers' => $total_travelers,
                'group_discount' => $group_discount ? [
                    'amount' => round($group_discount_amount, 2),
                    'amount_formatted' => yatra_format_price($group_discount_amount),
                    'label' => $group_discount_label,
                    'code' => $group_discount_code,
                    'applied_categories' => $group_discount['applied_categories'] ?? [],
                ] : null,
                'coupon_discount' => $coupon_discount_amount > 0 ? [
                    'amount' => round($coupon_discount_amount, 2),
                    'amount_formatted' => yatra_format_price($coupon_discount_amount),
                    'label' => $coupon_discount_label,
                    'code' => $coupon_code,
                ] : null,
                'coupon_error' => $coupon_error,
                'total_discount' => round($group_discount_amount + $coupon_discount_amount, 2),
                'total_discount_formatted' => yatra_format_price($group_discount_amount + $coupon_discount_amount),
                // Additional services (premium feature)
                'additional_services' => $additional_services,
                'services_total' => round($services_total, 2),
                'services_total_formatted' => yatra_format_price($services_total),
                // Itinerary costs (separate from services)
                'itinerary_costs' => $itinerary_costs,
                'itinerary_costs_total' => round($itinerary_costs_total, 2),
                'itinerary_costs_total_formatted' => yatra_format_price($itinerary_costs_total),
                'total_amount' => round($total_amount, 2),
                'total_amount_formatted' => yatra_format_price((float) $total_amount, null, $subtotal <= 0),
                'amount_due' => round($amount_due, 2),
                'amount_due_formatted' => yatra_format_price((float) $amount_due, null, $subtotal <= 0),
                'deposit_percentage' => $deposit_percentage,
                'partial_percentage' => $partial_percentage,
                // HTML for the pricing section
                'pricing_html' => $pricing_html,
                // Other bookings paid with this checkout (see yatra_checkout_linked_amount).
                'linked_amount' => round(max(0.0, (float) apply_filters('yatra_checkout_linked_amount', 0.0, is_array($session) ? $session : [], $payment_method)), 2),
                /**
                 * Prices of the other bookings paid with this checkout, so the
                 * sidebar listing them follows a coupon applied here.
                 *
                 * @param array  $items          List of ['id' => string, 'total_formatted' => string].
                 * @param array  $session        The booking session.
                 * @param string $payment_method full|deposit|partial.
                 * @since 3.2.0
                 */
                'linked_items' => array_values((array) apply_filters('yatra_checkout_linked_items', [], is_array($session) ? $session : [], $payment_method)),
            ],
        ]);
    }

    /**
     * Build HTML for the pricing summary section
     * This is returned via AJAX to update the pricing breakdown dynamically
     * Uses the pricing-summary.php template for rendering with Checkout model
     */
    private function buildPricingHtml(array $data): string
    {
        // Get session data to create Checkout model
        yatra_start_session();
        $session = yatra_get_booking_session();
        
        // Get trip data
        $trip_id = (int) ($session['trip_id'] ?? 0);
        if (empty($trip_id)) {
            return '<p>' . __('Pricing information not available.', 'yatra') . '</p>';
        }
        
        $tripRepository = new \Yatra\Repositories\TripRepository();
        $trip = $tripRepository->findPublished($trip_id);
        if (!$trip) {
            return '<p>' . __('Trip not found.', 'yatra') . '</p>';
        }
        
        // Build pricing calculation array from data (centralized pricing)
        $resolvedCurrentPrice = \Yatra\Services\TripPricingService::resolveRegularCurrentPrice($trip);
        $pricingCalculation = [
            'original_price' => $trip->original_price ?? 0,
            'discounted_price' => $resolvedCurrentPrice,
            'unit_price' => $data['price_per_person'] ?? $resolvedCurrentPrice,
            'pricing_type' => $session['pricing_type'] ?? 'regular',
            'base_amount' => $data['gross_total'] ?? 0,
            'subtotal' => $data['subtotal'] ?? $data['gross_total'] ?? 0,
            'taxable_amount' => $data['taxable_amount'] ?? 0,
            'gross_total' => $data['gross_total'] ?? 0,
            'final_total' => $data['total_amount'] ?? 0,
            'amount_due' => $data['amount_due'] ?? 0,
            'travelers_count' => $data['total_travelers'] ?? 1,
            'is_traveler_based' => $data['is_traveler_based'] ?? false,
            'category_breakdown' => $data['category_breakdown'] ?? [],
            'group_discount' => [
                'amount' => $data['group_discount_amount'] ?? 0,
                'label' => $data['group_discount_label'] ?? '',
            ],
            'coupon_discount' => [
                'code' => $data['coupon_code'] ?? '',
                'calculated_amount' => $data['coupon_discount_amount'] ?? 0,
                'label' => $data['coupon_discount_label'] ?? '',
            ],
            'total_discount_amount' => ($data['group_discount_amount'] ?? 0) + ($data['coupon_discount_amount'] ?? 0),
            'additional_services' => $data['additional_services'] ?? [],
            'services_total' => $data['services_total'] ?? 0,
            'itinerary_costs' => $data['itinerary_costs'] ?? [],
            'itinerary_costs_total' => $data['itinerary_costs_total'] ?? 0,
            'tax_calculation' => [
                'enable_tax' => $data['enable_tax'] ?? false,
                'tax_breakdown' => $data['tax_breakdown'] ?? [],
                'total_tax_amount' => $data['total_tax_amount'] ?? 0,
                'tax_inclusive' => $data['tax_inclusive'] ?? false,
            ],
            // Dynamic-pricing breakdown — without this, the AJAX-refreshed
            // sidebar would never show DP line items even though the page-load
            // path does. Keys match CalculationService's pricing_data shape so
            // Checkout::getDynamicPricing() returns identical results in both
            // render contexts.
            'dynamic_pricing'     => $data['dynamic_pricing'] ?? null,
            'unit_price_before_dp' => $data['unit_price_before_dp'] ?? null,
            'dp_total_adjustment' => $data['dp_total_adjustment'] ?? 0,
            // Authoritative post-DP per-category prices. Checkout::getCategoryBreakdown
            // keys off this to override the (potentially stale / pre-DP)
            // $pt->effective_price coming from session price_types — without
            // it, the AJAX recompute renders pre-DP rows while the rest of
            // the summary uses the post-DP base amount.
            'category_prices_post_dp' => $data['category_prices_post_dp'] ?? [],
            'currency' => $data['currency'] ?? null,
        ];
        
        // Update session with payment method if provided
        if (!empty($data['payment_method'])) {
            $session['payment_method'] = $data['payment_method'];
        }
        if (!empty($data['deposit_percentage'])) {
            $session['deposit_percentage'] = $data['deposit_percentage'];
        }
        if (!empty($data['partial_payment_percentage'])) {
            $session['partial_payment_percentage'] = $data['partial_payment_percentage'];
        }
        if (!empty($data['partial_percentage'])) {
            $session['partial_payment_percentage'] = $data['partial_percentage'];
        }

        if (!empty($data['payment_method']) || !empty($data['deposit_percentage']) || !empty($data['partial_percentage']) || !empty($data['partial_payment_percentage'])) {
            yatra_set_booking_session($session);
        }
        
        // Create Checkout model instance
        $checkout = new \Yatra\Models\Checkout($trip, $session, $pricingCalculation);

        // Surface dynamic-pricing breakdown to the template scope. The partial
        // reads `$dynamic_pricing` for the DP block; the page-load path
        // already sets this in booking-content.php.
        $dynamic_pricing = $pricingCalculation['dynamic_pricing'] ?? null;
        $currency = $pricingCalculation['currency'] ?? null;

        // Load the template (uses $checkout model)
        $template_path = YATRA_PLUGIN_PATH . 'templates/partials/pricing-summary.php';
        
        if (!file_exists($template_path)) {
            return '<p>' . __('Template not found.', 'yatra') . '</p>';
        }
        
        // Use output buffering to capture the template output
        ob_start();
        include $template_path;
        return ob_get_clean();
    }

    /**
     * Remove coupon code from booking session
     */
    public function remove_coupon(WP_REST_Request $request): WP_REST_Response
    {
        yatra_start_session();

        $data = $request->get_json_params() ?? [];

        // M-2: restore CSRF protection stripped by public_permission_callback.
        if (($blocked = $this->guardPublicBookingMutation($request, $data)) !== null) {
            return $blocked;
        }

        $session = yatra_get_booking_session();

        // Same booking_token rehydration as apply_coupon — handle REST
        // requests that arrive without a propagated PHPSESSID.
        if (empty($session) || empty($session['trip_id'])) {
            $token = null;
            if (!empty($data['booking_token']) && is_string($data['booking_token'])) {
                $token = sanitize_text_field((string) $data['booking_token']);
            } elseif (isset($_GET['booking_token']) && is_string($_GET['booking_token'])) {
                $token = sanitize_text_field((string) wp_unslash($_GET['booking_token']));
            }
            if ($token) {
                $transient_data = get_transient($token);
                if (is_array($transient_data) && !empty($transient_data['trip_id'])) {
                    $session = $transient_data;
                    $_SESSION['yatra_booking'] = $session;
                    $_SESSION['yatra_booking_token'] = $token;
                }
            }
        }

        if (empty($session)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('No active booking session found.', 'yatra'),
            ], 400);
        }
        
        // Remove coupon directly from session to avoid array_merge issues
        if (isset($_SESSION['yatra_booking']['coupon'])) {
            unset($_SESSION['yatra_booking']['coupon']);
        }
        $_SESSION['yatra_booking']['timestamp'] = time();

        // Also update local session array for calculation
        unset($session['coupon']);
        $session['timestamp'] = time();

        // Persist the coupon removal to the transient too — without this,
        // the next /booking/summary AJAX (which the JS calls right after
        // this endpoint) re-reads the still-couponed transient and the
        // sidebar shows the coupon discount as if it never went away.
        // `yatra_set_booking_session()` array_merges `$_SESSION['yatra_booking']`
        // (already coupon-less above) with the passed data and writes the
        // result into the transient keyed by the existing booking token.
        yatra_set_booking_session($session);

        // Ensure session data is written immediately
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $total_amount = $this->calculateSessionTotal($session);
        
        return new WP_REST_Response([
            'success' => true,
            'message' => __('Coupon removed.', 'yatra'),
            'data' => [
                'new_total' => $total_amount,
                'new_total_formatted' => yatra_format_price($total_amount),
            ],
        ]);
    }

    /**
     * Calculate total amount from session
     * Uses CalculationService to get accurate pricing (without coupon)
     */
    private function calculateSessionTotal(array $session): float
    {
        // Use CalculationService to get accurate base pricing
        $calculationService = new \Yatra\Services\CalculationService();
        
        try {
            // Calculate pricing WITHOUT coupon (we're calculating this to apply coupon to it)
            $pricing = $calculationService->calculateFromSession($session, '');
            
            // Return gross_total (base amount before discounts but after any group discounts)
            $total = $pricing['gross_total'] ?? 0;
            
            return (float) $total;
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * @deprecated Use DiscountService::calculateCouponDiscount() instead
     * Calculate discount amount
     */
    private function calculateDiscountAmount(\stdClass $discount, float $total, array $session): float
    {
        $discount_amount = 0;
        
        // Check if group discount applies
        if ($discount->is_group_discount && !empty($discount->min_group_size)) {
            $travelers = (int) ($session['travelers'] ?? 1);
            if ($travelers >= (int) $discount->min_group_size && !empty($discount->group_discount_amount)) {
                // Apply group discount
                if ($discount->group_discount_type === 'percentage') {
                    $discount_amount = $total * ((float) $discount->group_discount_amount / 100);
                } else {
                    $discount_amount = (float) $discount->group_discount_amount;
                }
            }
        }
        
        // If no group discount, apply regular discount
        if ($discount_amount === 0) {
            if ($discount->type === 'percentage') {
                $discount_amount = $total * ((float) $discount->amount / 100);
            } else {
                $discount_amount = (float) $discount->amount;
            }
        }
        
        // Apply max discount cap if set
        if (!empty($discount->max_discount_amount) && $discount_amount > (float) $discount->max_discount_amount) {
            $discount_amount = (float) $discount->max_discount_amount;
        }
        
        // Ensure discount doesn't exceed total
        if ($discount_amount > $total) {
            $discount_amount = $total;
        }
        
        return round($discount_amount, 2);
    }

    /**
     * Get coupon usage count by user
     */
    private function getCouponUsageByUser(string $discount_code, int $user_id): int
    {
        // Use AvailabilityService to check discount code usage
        return $this->availabilityService->getDiscountCodeUsage($user_id, strtoupper(sanitize_text_field($discount_code)));
    }
}

