<?php

declare(strict_types=1);

namespace Yatra\Controllers;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Yatra\Services\CustomerService;
use Yatra\Validators\CustomerValidator;
use Yatra\Exceptions\ValidationException;
use Yatra\Utils\Logger;

/**
 * Customer REST API Controller
 * 
 * Handles HTTP requests only - delegates business logic to CustomerService.
 * 
 * NO DATABASE QUERIES OR BUSINESS LOGIC IN THIS FILE.
 * 
 * @package Yatra\Controllers
 */
class CustomerController extends BaseController
{
    /**
     * Customer service instance
     */
    private CustomerService $customerService;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->customerService = new CustomerService();
    }

    /**
     * Register routes
     */
    public function register_routes(): void
    {
        $namespace = 'yatra/v1';
        $base = 'customers';

        // =====================
        // CUSTOMER (FRONTEND) ROUTES
        // =====================
        
        // Get current customer profile
        register_rest_route($namespace, '/' . $base . '/me', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMe'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
            [
                'methods' => \WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateMe'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Change current customer's account password
        register_rest_route($namespace, '/' . $base . '/me/password', [
            [
                'methods' => \WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateMyPassword'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Request an account email change (WordPress pending-change pattern:
        // a confirmation link is emailed to the new address; nothing changes yet).
        // The confirmation link itself is a normal front-end URL handled by
        // AccountPageHandler — NOT a REST route — because a browser GET to REST
        // carries no nonce and would be treated as anonymous.
        register_rest_route($namespace, '/' . $base . '/me/email', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'updateMyEmail'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Re-send the confirmation email for an already-pending email change.
        register_rest_route($namespace, '/' . $base . '/me/email/resend', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'resendMyEmailConfirmation'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Cancel (dismiss) a pending email change — deletes the stored token.
        register_rest_route($namespace, '/' . $base . '/me/email', [
            [
                'methods' => \WP_REST_Server::DELETABLE,
                'callback' => [$this, 'cancelMyEmailChange'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Current customer's bookings
        register_rest_route($namespace, '/' . $base . '/my-bookings', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMyBookings'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        register_rest_route($namespace, '/' . $base . '/my-bookings/(?P<id>\d+)', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMyBooking'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
        ]);

        // Ask to change or cancel one of my bookings.
        register_rest_route($namespace, '/' . $base . '/my-bookings/(?P<id>\d+)/requests', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'createMyBookingRequest'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                    'type' => ['required' => true, 'type' => 'string', 'enum' => \Yatra\Services\CustomerRequestService::TYPES],
                    'message' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
                ],
            ],
        ]);

        // Complete or correct my travellers' details after booking.
        register_rest_route($namespace, '/' . $base . '/my-bookings/(?P<id>\d+)/travelers', [
            [
                'methods' => \WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateMyBookingTravelers'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                    'travelers' => ['required' => true, 'type' => 'array'],
                ],
            ],
        ]);

        // Current customer's payments
        register_rest_route($namespace, '/' . $base . '/my-payments', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMyPayments'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Current customer's documents
        register_rest_route($namespace, '/' . $base . '/my-documents', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMyDocuments'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // Current customer's support tickets
        register_rest_route($namespace, '/' . $base . '/my-support-tickets', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getMySupportTickets'],
                'permission_callback' => [$this, 'checkCustomerPermission'],
            ],
        ]);

        // =====================
        // ADMIN ROUTES
        // =====================

        // List + create customers. List gates on view, create gates
        // on edit (creating a customer is a write).
        register_rest_route($namespace, '/' . $base, [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getCustomers'],
                'permission_callback' => [$this, 'checkCanView'],
            ],
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'createCustomer'],
                'permission_callback' => [$this, 'checkCanEdit'],
            ],
        ]);

        // Single customer — read / update / delete with distinct caps.
        register_rest_route($namespace, '/' . $base . '/(?P<id>\d+)', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getCustomer'],
                'permission_callback' => [$this, 'checkCanView'],
            ],
            [
                'methods' => \WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateCustomer'],
                'permission_callback' => [$this, 'checkCanEdit'],
            ],
            [
                'methods' => \WP_REST_Server::DELETABLE,
                'callback' => [$this, 'deleteCustomer'],
                'permission_callback' => [$this, 'checkCanEdit'],
            ],
        ]);

        // Customer bookings list — view cap.
        register_rest_route($namespace, '/' . $base . '/(?P<id>\d+)/bookings', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getCustomerBookings'],
                'permission_callback' => [$this, 'checkCanView'],
            ],
        ]);

        // Merge customers — destructive write. Edit cap.
        register_rest_route($namespace, '/' . $base . '/merge', [
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'mergeCustomers'],
                'permission_callback' => [$this, 'checkCanEdit'],
            ],
        ]);

        // Customer statistics — view cap.
        // CSV of every customer (3.2).
        register_rest_route($namespace, '/' . $base . '/export', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => static function () {
                return new \WP_REST_Response(['success' => true, 'data' => (new \Yatra\Services\BookingExportService())->customersCsv()]);
            },
            'permission_callback' => static function (): bool {
                return current_user_can('yatra_export_customers');
            },
        ]);

        register_rest_route($namespace, '/' . $base . '/stats', [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'getCustomerStats'],
                'permission_callback' => [$this, 'checkCanView'],
            ],
        ]);
    }

    /**
     * Check if user is logged in (for /me, /my-bookings etc. — these
     * are customer-facing endpoints that work for any logged-in WP
     * user, not just team members).
     */
    public function checkCustomerPermission(): bool
    {
        return is_user_logged_in();
    }

    /**
     * Granular admin-side permission checks. WP administrators pass
     * every cap via the Team module's admin-fallback filter, so an
     * explicit `manage_options` check isn't needed here.
     */
    public function checkCanView(): bool
    {
        return current_user_can('yatra_view_customers');
    }

    public function checkCanEdit(): bool
    {
        return current_user_can('yatra_edit_customers');
    }

    /**
     * @deprecated Kept for any external code referencing the old
     * method name. The previous implementation OR-ed
     * `yatra_manage_customers` which was never registered anywhere
     * — that arm has been removed because it was always false in
     * practice. Routes to view-only — admin users still pass via
     * the admin-fallback layer.
     */
    public function checkAdminPermission(): bool
    {
        return $this->checkCanView();
    }

    // =========================================================================
    // FRONTEND ENDPOINTS (Current User)
    // =========================================================================

    /**
     * GET /customers/me - Get current customer profile
     */
    public function getMe(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        $profile = $this->customerService->getAccountProfileForUser($userId);

        if ($profile === null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Customer profile not found.', 'yatra'),
            ], 404);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $profile,
        ]);
    }

    /**
     * PUT /customers/me - Update current customer profile
     */
    public function updateMe(WP_REST_Request $request)
    {
        try {
            $userId = get_current_user_id();
            $data = $request->get_json_params();

            // Email is the account login and is intentionally NOT editable from
            // the account profile. Strip it server-side so it can never be
            // changed via this endpoint, regardless of what the client sends.
            if (is_array($data)) {
                unset($data['email'], $data['user_email']);
            }

            Logger::apiRequest('/customers/me', 'PUT', $data);

            $customer = $this->customerService->getCustomerByUserId($userId);

            if (!$customer) {
                // No customer record yet (e.g. registered but never booked).
                // Create one linked to this user so the profile persists instead
                // of failing. Email stays the account login (never client-set).
                $wpUser = get_user_by('id', $userId);
                if (!$wpUser) {
                    return $this->not_found(__('Customer profile not found', 'yatra'));
                }

                $createData = CustomerValidator::sanitize($data);
                $createData['user_id'] = $userId;
                $createData['email']   = $wpUser->user_email;
                if (empty($createData['first_name'])) {
                    $createData['first_name'] = $wpUser->first_name !== ''
                        ? $wpUser->first_name
                        : ($wpUser->display_name !== '' ? $wpUser->display_name : $wpUser->user_login);
                }
                if (empty($createData['last_name'])) {
                    $createData['last_name'] = (string) $wpUser->last_name;
                }

                $createResult = $this->customerService->createCustomer($createData);
                if (empty($createResult['success'])) {
                    Logger::warning('Could not create customer profile on update', ['user_id' => $userId, 'result' => $createResult]);
                    return $this->error_response($createResult['message'] ?? __('Failed to save profile.', 'yatra'), 400);
                }

                return $this->success_response($this->customerService->getAccountProfileForUser($userId));
            }

            $customerId = (int) $customer['id'];
            
            // Validate and sanitize input data
            CustomerValidator::validateUpdate($data, $customerId);
            $data = CustomerValidator::sanitize($data);

            $result = $this->customerService->updateCustomer($customerId, $data);

            if (!$result['success']) {
                Logger::warning("Customer profile update failed", ['customer_id' => $customerId, 'user_id' => $userId, 'result' => $result]);
                return $this->error_response($result['message'] ?? 'Failed to update customer profile', 400);
            }

            Logger::info("Customer profile updated successfully", ['customer_id' => $customerId, 'user_id' => $userId]);

            // updateCustomer() returns success/message only — return the fresh
            // profile so the response carries the updated values (and avoids an
            // "undefined key data" warning).
            return $this->success_response(
                $this->customerService->getAccountProfileForUser($userId)
            );
            
        } catch (\Exception $e) {
            Logger::error("Failed to update customer profile", ['user_id' => $userId ?? 0, 'data' => $data ?? [], 'error' => $e->getMessage()]);
            return $this->handle_exception($e);
        }
    }

    /**
     * PUT /customers/me/password - Change the current customer's account password.
     *
     * Requires the correct current password, then sets the new one and refreshes
     * the auth cookie so the customer stays logged in (wp_set_password otherwise
     * invalidates the current session).
     */
    public function updateMyPassword(WP_REST_Request $request)
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $this->error_response(__('Authentication required.', 'yatra'), 401);
        }

        $data        = $request->get_json_params();
        $current     = isset($data['current_password']) ? (string) $data['current_password'] : '';
        $newPassword = isset($data['new_password']) ? (string) $data['new_password'] : '';

        if ($current === '' || $newPassword === '') {
            return $this->error_response(__('Current and new password are required.', 'yatra'), 400);
        }

        $user = get_user_by('id', $userId);
        // Passwords are checked and stored in WordPress's slashed form, like
        // wp-login.php; an account saved by Yatra before 3.3.2 may still hold the
        // unslashed hash (see PasswordHelper).
        $currentMatches = $user && (
            wp_check_password(\Yatra\Helpers\PasswordHelper::forWordPress($current), $user->user_pass, $userId)
            || wp_check_password($current, $user->user_pass, $userId)
        );
        if (!$currentMatches) {
            return $this->error_response(__('Your current password is incorrect.', 'yatra'), 400);
        }

        wp_set_password(\Yatra\Helpers\PasswordHelper::forWordPress($newPassword), $userId);

        // wp_set_password() invalidates the session token / logs the user out.
        // Re-establish the current session so the account page stays authenticated.
        wp_set_current_user($userId);
        wp_set_auth_cookie($userId, true);

        Logger::info('Customer changed account password', ['user_id' => $userId]);

        return $this->success_response(['updated' => true]);
    }

    /**
     * POST /customers/me/email - Request a change to the account login email.
     *
     * Follows WordPress core's pending-change pattern: the email is NOT changed
     * here. A confirmation link is emailed to the NEW address; the change only
     * applies once the customer clicks it (confirmed by AccountPageHandler).
     */
    public function updateMyEmail(WP_REST_Request $request)
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $this->error_response(__('Authentication required.', 'yatra'), 401);
        }

        $data = $request->get_json_params();
        $newEmail = '';
        if (is_array($data)) {
            $newEmail = (string) ($data['email'] ?? $data['new_email'] ?? '');
        }

        $result = $this->customerService->requestEmailChange($userId, $newEmail);

        return new WP_REST_Response($result, empty($result['success']) ? 400 : 200);
    }

    /**
     * POST /customers/me/email/resend - Re-send the confirmation link for a
     * pending email change (reuses the existing token; nothing else changes).
     */
    public function resendMyEmailConfirmation(WP_REST_Request $request)
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $this->error_response(__('Authentication required.', 'yatra'), 401);
        }

        $result = $this->customerService->resendEmailChangeConfirmation($userId);

        return new WP_REST_Response($result, empty($result['success']) ? 400 : 200);
    }

    /**
     * DELETE /customers/me/email - Cancel (dismiss) a pending email change,
     * discarding the stored token so the emailed link stops working.
     */
    public function cancelMyEmailChange(WP_REST_Request $request)
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $this->error_response(__('Authentication required.', 'yatra'), 401);
        }

        $result = $this->customerService->cancelEmailChange($userId);

        return new WP_REST_Response($result, empty($result['success']) ? 400 : 200);
    }

    /**
     * Attach "when is the balance due?" to a booking payload, if anything knows.
     *
     * Yatra core does not decide payment schedules — Yatra Pro's Scheduled
     * Payments module does, and it owns both the stored instalments and the
     * settings that date a plain balance. So core asks, and renders whatever
     * comes back. With Pro absent, older, or the feature switched off the filter
     * answers null and the payload is byte-for-byte what it was before, which is
     * what keeps this safe to ship to every existing site.
     *
     * `source` tells the caller how much to trust the dates: 'scheduled' means
     * rows that will actually be charged or chased, 'projected' means the dates
     * the operator's own settings imply. Display them differently.
     *
     * @param object|array $booking
     * @return object|array The same payload, with payment_schedule set when known.
     */
    private function withPaymentSchedule($booking)
    {
        if (!$booking) {
            return $booking;
        }

        $schedule = apply_filters('yatra_booking_payment_schedule', null, (object) $booking);

        if (!is_array($schedule)) {
            return $booking;
        }

        if (is_array($booking)) {
            $booking['payment_schedule'] = $schedule;

            return $booking;
        }

        $booking->payment_schedule = $schedule;

        return $booking;
    }

    /**
     * GET /customers/my-bookings - Get current customer's bookings
     */
    public function getMyBookings(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        // Get bookings by user ID (checks both customer_id and user_id)
        $bookings = $this->customerService->getBookingsByUserId($userId);

        // So the list can show the next payment due, not only the amount.
        foreach ($bookings as $i => $row) {
            $bookings[$i] = $this->withPaymentSchedule($row);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    public function getMyBooking(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        $bookingId = (int) $request->get_param('id');

        $booking = $this->customerService->getBookingDetailsForUser($userId, $bookingId);

        if (!$booking) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Booking not found.', 'yatra'),
            ], 404);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $this->withCustomerRequests($this->withPaymentSchedule($booking), $bookingId),
        ]);
    }

    /**
     * The booking's change/cancel requests and whether a new one can be sent.
     *
     * @param mixed $booking
     * @return mixed
     */
    private function withCustomerRequests($booking, int $bookingId)
    {
        $row = (new \Yatra\Repositories\BookingRepository())->find($bookingId);
        if (!$row) {
            return $booking;
        }
        $eligibility = \Yatra\Services\CustomerRequestService::eligibility($row);
        $extra = [
            'customer_requests' => array_map(
                [\Yatra\Services\CustomerRequestService::class, 'forCustomer'],
                \Yatra\Services\CustomerRequestService::requestsOf($row)
            ),
            'can_request_change' => $eligibility['allowed'],
            // Completing traveller details from the account.
            'traveler_form_fields' => \Yatra\Services\TravellerDetailsService::fields($row),
            'travelers_missing' => \Yatra\Services\TravellerDetailsService::missing($row),
            'can_edit_travelers' => \Yatra\Services\TravellerDetailsService::eligibility($row)['allowed'],
            'customer_requests_enabled' => \Yatra\Services\SettingsService::isEnabled('customer_requests_enabled'),
            'request_unavailable_reason' => $eligibility['allowed'] ? '' : $eligibility['reason'],
            // Refund-by-days policy (3.3.5): what cancelling today would refund. Null when no tiers are set.
            'cancellation_refund_quote' => \Yatra\Services\CancellationPolicyService::quote($row),
            'cancellation_refund_policy' => \Yatra\Services\CancellationPolicyService::describe(
                \Yatra\Services\CancellationPolicyService::tiers((int) ($row->trip_id ?? 0))
            ),
        ];
        if (is_array($booking)) {
            return array_merge($booking, $extra);
        }
        if (is_object($booking)) {
            foreach ($extra as $k => $v) {
                $booking->$k = $v;
            }
        }

        return $booking;
    }

    /**
     * PUT /customers/my-bookings/{id}/travelers — complete traveller details.
     */
    public function updateMyBookingTravelers(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        $bookingId = (int) $request->get_param('id');
        if (!$this->customerService->getBookingDetailsForUser($userId, $bookingId)) {
            return new WP_REST_Response(['success' => false, 'message' => __('Booking not found.', 'yatra')], 404);
        }
        $travelers = $request->get_param('travelers');
        $result = (new \Yatra\Services\TravellerDetailsService())->update(
            $bookingId,
            is_array($travelers) ? $travelers : [],
            $userId
        );

        return new WP_REST_Response($result, $result['success'] ? 200 : 400);
    }

    /**
     * POST /customers/my-bookings/{id}/requests — ask to change or cancel.
     */
    public function createMyBookingRequest(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        $bookingId = (int) $request->get_param('id');

        // Only the customer's own booking (same check as the booking page).
        if (!$this->customerService->getBookingDetailsForUser($userId, $bookingId)) {
            return new WP_REST_Response(['success' => false, 'message' => __('Booking not found.', 'yatra')], 404);
        }

        $result = (new \Yatra\Services\CustomerRequestService())->submit(
            $bookingId,
            (string) $request->get_param('type'),
            (string) $request->get_param('message'),
            $userId
        );

        return new WP_REST_Response($result, $result['success'] ? 201 : 400);
    }

    /**
     * GET /customers/my-payments - Get current customer's payments
     */
    public function getMyPayments(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        $customer = $this->customerService->getCustomerByUserId($userId);

        if ($customer) {
            $payments = $this->customerService->getCustomerPayments((int) $customer['id']);
        } else {
            $payments = $this->customerService->getPaymentsByUserId($userId);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $payments,
        ]);
    }

    /**
     * GET /customers/my-documents - Get current customer's documents
     */
    public function getMyDocuments(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        $customer = $this->customerService->getCustomerByUserId($userId);

        if (!$customer) {
            $bookings = $this->customerService->getBookingsByUserId($userId, 1000);
            $documents = $this->customerService->getDocumentsForBookings($bookings, 0);

            return new WP_REST_Response([
                'success' => true,
                'data' => is_array($documents) ? $documents : [],
            ]);
        }

        $documents = $this->customerService->getCustomerDocuments((int) $customer['id']);

        return new WP_REST_Response([
            'success' => true,
            'data' => $documents,
        ]);
    }

    /**
     * GET /customers/my-support-tickets - Get current customer's support tickets
     */
    public function getMySupportTickets(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        $customer = $this->customerService->getCustomerByUserId($userId);

        if (!$customer) {
            return new WP_REST_Response([
                'success' => true,
                'data' => [],
            ]);
        }

        $tickets = $this->customerService->getCustomerSupportTickets((int) $customer['id']);

        return new WP_REST_Response([
            'success' => true,
            'data' => $tickets,
        ]);
    }

    // =========================================================================
    // ADMIN ENDPOINTS
    // =========================================================================

    /**
     * GET /customers - List all customers
     */
    public function getCustomers(WP_REST_Request $request): WP_REST_Response
    {
        $filters = [
            'page' => (int) ($request->get_param('page') ?: 1),
            'per_page' => (int) ($request->get_param('per_page') ?: 20),
            'status' => $request->get_param('status') ?: '',
            'search' => $request->get_param('search') ?: '',
            'orderby' => $request->get_param('orderby') ?: 'created_at',
            'order' => $request->get_param('order') ?: 'desc',
        ];

        $result = $this->customerService->getCustomers($filters);

        return new WP_REST_Response([
            'success' => true,
            'data' => $result['data'],
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'pages' => $result['pages'] ?? $result['total_pages'] ?? 1,
        ]);
    }

    /**
     * GET /customers/{id} - Get single customer
     */
    public function getCustomer(WP_REST_Request $request): WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $customer = $this->customerService->getCustomer($id);

        if (!$customer) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Customer not found.', 'yatra'),
            ], 404);
        }

        // Return both legacy flat fields and wrapped data for UI compatibility
        return new WP_REST_Response(array_merge([
            'success' => true,
            'data' => $customer,
        ], is_array($customer) ? $customer : []));
    }

    /**
     * POST /customers - Create customer
     */
    public function createCustomer(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        // Creating a WordPress login account is a higher-privilege action than
        // adding a CRM record, so it needs the WP user-creation capability. A
        // staffer who can manage customers but not create users simply gets a
        // CRM-only record — the request still succeeds.
        if (!empty($data['create_account']) && !current_user_can('create_users')) {
            unset($data['create_account']);
        }

        $result = $this->customerService->createCustomer($data);

        // A confirmation request (email already has a login) is not an error — the
        // client shows a prompt and re-submits with confirm_link_existing. Return
        // 200 so it isn't treated as a failed request.
        if (!empty($result['needs_link_confirmation'])) {
            return new WP_REST_Response($result, 200);
        }

        if (!$result['success']) {
            return new WP_REST_Response($result, 400);
        }

        return new WP_REST_Response($result, 201);
    }

    /**
     * PUT /customers/{id} - Update customer
     */
    public function updateCustomer(WP_REST_Request $request): WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $data = $request->get_json_params();

        // Adding a login account from the edit form is the same higher-privilege
        // action as on create, so it needs the WP user-creation capability. A
        // staffer who can edit customers but not create users just saves the edit
        // without an account being made.
        if (is_array($data) && !empty($data['create_account']) && !current_user_can('create_users')) {
            unset($data['create_account']);
        }

        $result = $this->customerService->updateCustomer($id, $data);

        // Confirmation request (email already has a login) — not an error; 200 so
        // the client can prompt and re-submit with confirm_link_existing.
        if (!empty($result['needs_link_confirmation'])) {
            return new WP_REST_Response($result, 200);
        }

        if (!$result['success']) {
            return new WP_REST_Response($result, 400);
        }

        return new WP_REST_Response($result);
    }

    /**
     * DELETE /customers/{id} - Delete customer
     */
    public function deleteCustomer(WP_REST_Request $request): WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $result = $this->customerService->deleteCustomer($id);

        if (!$result['success']) {
            return new WP_REST_Response($result, 400);
        }

        return new WP_REST_Response($result);
    }

    /**
     * GET /customers/{id}/bookings - Get customer's bookings (admin)
     */
    public function getCustomerBookings(WP_REST_Request $request): WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $limit = (int) ($request->get_param('limit') ?: 10);

        $bookings = $this->customerService->getCustomerBookings($id, $limit);
        foreach ($bookings as $booking) {
            // The travel agency it was booked by, when Yatra Pro knows one.
            $agency = \Yatra\Services\BookingService::agencyOf((int) ($booking->id ?? 0));
            $booking->agency_id = $agency['agency_id'];
            $booking->agency_name = $agency['agency_name'];
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    /**
     * POST /customers/merge - Merge two customers
     */
    public function mergeCustomers(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();
        $sourceId = (int) ($data['source_id'] ?? 0);
        $targetId = (int) ($data['target_id'] ?? 0);

        if (!$sourceId || !$targetId) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Both source and target customer IDs are required.', 'yatra'),
            ], 400);
        }

        $result = $this->customerService->mergeCustomers($sourceId, $targetId);

        if (!$result['success']) {
            return new WP_REST_Response($result, 400);
        }

        return new WP_REST_Response($result);
    }

    /**
     * GET /customers/stats - Get customer statistics
     */
    public function getCustomerStats(WP_REST_Request $request): WP_REST_Response
    {
        $stats = $this->customerService->getStats();
        return new WP_REST_Response($stats ?? []);
    }
}
