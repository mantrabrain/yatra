<?php

declare(strict_types=1);

namespace Yatra\Repositories;

use Yatra\Database\Tables\BookingPaymentsTable;
use Yatra\Database\Tables\BookingsTable;
use Yatra\Database\Tables\TripsTable;

/**
 * Payment Repository
 * 
 * Handles all database operations for booking payments.
 * 
 * @package Yatra\Repositories
 */
class PaymentRepository extends BaseRepository
{
    /**
     * Table name without prefix
     */
    // private const TABLE_NAME = 'yatra_booking_payments';

    /** @var bool|null */
    private ?bool $customerColumnExists = null;

    /**
     * Get full table name with prefix
     */
    protected function getTableName(): string
    {
        return BookingPaymentsTable::getTableName();
    }

    private function hasCustomerColumn(): bool
    {
        if ($this->customerColumnExists !== null) {
            return $this->customerColumnExists;
        }

        $table = esc_sql($this->getTableName());
        $column = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'customer_id'",
                $table
            )
        );

        $this->customerColumnExists = ((int) $column) > 0;
        return $this->customerColumnExists;
    }

    /**
     * Every gateway value stored on at least one payment.
     *
     * @return string[]
     */
    public function getDistinctGateways(): array
    {
        $table = $this->getTableName();
        $values = $this->wpdb->get_col("SELECT DISTINCT gateway FROM {$table} WHERE gateway IS NOT NULL AND gateway <> ''");

        return is_array($values) ? array_map('strval', $values) : [];
    }

    /**
     * Get bookings table name
     */
    protected function getBookingsTable(): string
    {
        return BookingsTable::getTableName();
    }

    /**
     * Get trips table name
     */
    protected function getTripsTable(): string
    {
        return TripsTable::getTableName();
    }

    /**
     * Get paginated payments with filters
     * 
     * @param array $filters Filter options
     * @return array {data: array, total: int, page: int, per_page: int, total_pages: int}
     */
    public function paginate(array $filters = []): array
    {
        $table = $this->getTableName();
        $bookings_table = $this->getBookingsTable();
        $trips_table = $this->getTripsTable();

        // Pagination
        $page = max(1, (int) ($filters['page'] ?? 1));
        $per_page = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $offset = ($page - 1) * $per_page;

        // Build WHERE clause. Payments of a deleted booking stay in the table
        // (money records are never destroyed) but are not listed: they have no
        // booking to open, customer or trip to show.
        $where_clauses = ['(p.booking_id IS NULL OR p.booking_id = 0 OR b.id IS NOT NULL)'];
        $where_values = [];

        if (!empty($filters['booking_id'])) {
            $where_clauses[] = 'p.booking_id = %d';
            $where_values[] = (int) $filters['booking_id'];
        }

        // A trip's payments (Trips → "View payments"): through the booking.
        if (!empty($filters['trip_id'])) {
            $where_clauses[] = 'b.trip_id = %d';
            $where_values[] = (int) $filters['trip_id'];
        }

        if (!empty($filters['status'])) {
            $where_clauses[] = 'p.status = %s';
            $where_values[] = sanitize_text_field($filters['status']);
        }

        if (!empty($filters['gateway'])) {
            $where_clauses[] = 'p.gateway = %s';
            $where_values[] = sanitize_text_field($filters['gateway']);
        }

        // Several stored spellings of one method (e.g. "bank_transfer" from checkout
        // and "Bank Transfer" typed into a manual payment). See PaymentService::getPayments().
        if (!empty($filters['gateway_in']) && is_array($filters['gateway_in'])) {
            $gateways = array_values(array_map(static function ($gateway) {
                return (string) $gateway;
            }, $filters['gateway_in']));
            $where_clauses[] = 'p.gateway IN (' . implode(',', array_fill(0, count($gateways), '%s')) . ')';
            $where_values = array_merge($where_values, $gateways);
        }

        if (!empty($filters['search'])) {
            $search_like = '%' . $this->wpdb->esc_like(sanitize_text_field($filters['search'])) . '%';
            $where_clauses[] = '(p.transaction_id LIKE %s OR b.reference LIKE %s OR b.contact_email LIKE %s)';
            $where_values = array_merge($where_values, [$search_like, $search_like, $search_like]);
        }

        if (!empty($filters['date_from'])) {
            $where_clauses[] = 'p.created_at >= %s';
            $where_values[] = sanitize_text_field($filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $where_clauses[] = 'p.created_at <= %s';
            $where_values[] = sanitize_text_field($filters['date_to']);
        }

        $where_sql = implode(' AND ', $where_clauses);

        // Get total count
        $count_query = "SELECT COUNT(*) 
                        FROM {$table} p
                        LEFT JOIN {$bookings_table} b ON p.booking_id = b.id
                        WHERE {$where_sql}";
        if (!empty($where_values)) {
            $count_query = $this->wpdb->prepare($count_query, ...$where_values);
        }
        $total = (int) $this->wpdb->get_var($count_query);

        // Resolve the sort column from a strict whitelist. ORDER BY cannot be
        // parameterised with $wpdb->prepare (that's for values), so the column
        // MUST come from this map of known-safe expressions and the direction is
        // constrained to ASC/DESC — user input never reaches the SQL directly.
        $sortColumns = [
            'payment'      => 'p.id',
            'customer'     => 'b.contact_first_name',
            'amount'       => 'p.amount',
            'method'       => 'p.gateway',
            'status'       => 'p.status',
            'date'         => 'p.created_at',
            'payment_date' => 'p.created_at',
            'created_at'   => 'p.created_at',
            'transaction_id' => 'p.transaction_id',
        ];
        $orderColumn = $sortColumns[(string) ($filters['orderby'] ?? '')] ?? 'p.created_at';
        $orderDir = strtoupper((string) ($filters['order'] ?? '')) === 'ASC' ? 'ASC' : 'DESC';
        // Stable tie-breaker so equal values keep a deterministic order across pages.
        $order_sql = $orderColumn . ' ' . $orderDir . ', p.id DESC';

        // Get payments with booking and trip info
        $query = "SELECT p.*, 
                         b.reference as booking_reference,
                         b.contact_email,
                         b.contact_first_name,
                         b.contact_last_name,
                         b.customer_id as booking_customer_id,
                         t.title as trip_title
                  FROM {$table} p
                  LEFT JOIN {$bookings_table} b ON p.booking_id = b.id
                  LEFT JOIN {$trips_table} t ON b.trip_id = t.id
                  WHERE {$where_sql}
                  ORDER BY {$order_sql}
                  LIMIT %d OFFSET %d";

        $query_values = array_merge($where_values, [$per_page, $offset]);
        $payments = $this->wpdb->get_results($this->wpdb->prepare($query, ...$query_values));

        return [
            'data' => $payments ?: [],
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => (int) ceil($total / $per_page),
        ];
    }

    /**
     * Find payment by ID with booking info
     * 
     * @param int $id Payment ID
     * @return object|null
     */
    public function findWithBooking(int $id): ?object
    {
        $table = $this->getTableName();
        $bookings_table = $this->getBookingsTable();
        $trips_table = $this->getTripsTable();

        $query = $this->wpdb->prepare(
            "SELECT p.*, 
                    b.reference as booking_reference,
                    b.user_id as booking_user_id,
                    b.contact_email,
                    b.contact_first_name,
                    b.contact_last_name,
                    b.contact_data,
                    b.contact_country,
                    b.customer_id,
                    b.total_amount as booking_total_amount,
                    b.amount_paid as booking_amount_paid,
                    b.amount_due as booking_amount_due,
                    b.travel_date as travel_date,
                    b.end_date as booking_end_date,
                    b.trip_id as trip_id,
                    b.payment_method as payment_method,
                    t.title as trip_title,
                    t.duration_days as trip_duration_days,
                    t.duration_nights as trip_duration_nights
             FROM {$table} p
             LEFT JOIN {$bookings_table} b ON p.booking_id = b.id
             LEFT JOIN {$trips_table} t ON b.trip_id = t.id
             WHERE p.id = %d",
            $id
        );

        return $this->wpdb->get_row($query) ?: null;
    }

    /**
     * Find payments by booking ID
     * 
     * @param int $bookingId Booking ID
     * @return array
     */
    public function findByBookingId(int $bookingId): array
    {
        $table = $this->getTableName();

        $query = $this->wpdb->prepare(
            "SELECT * FROM {$table} WHERE booking_id = %d ORDER BY created_at DESC",
            $bookingId
        );

        return $this->wpdb->get_results($query) ?: [];
    }

    /**
     * Find the latest payment for a booking
     * 
     * @param int $bookingId Booking ID
     * @return object|null
     */
    public function findLatestByBookingId(int $bookingId): ?object
    {
        $table = $this->getTableName();

        $query = $this->wpdb->prepare(
            "SELECT * FROM {$table} WHERE booking_id = %d ORDER BY created_at DESC, id DESC LIMIT 1",
            $bookingId
        );

        return $this->wpdb->get_row($query) ?: null;
    }

    /**
     * Find payment by transaction ID
     * 
     * @param string $transactionId Transaction ID
     * @return object|null
     */
    public function findByTransactionId(string $transactionId): ?object
    {
        $table = $this->getTableName();

        $query = $this->wpdb->prepare(
            // Oldest first: when one payment pays several bookings (one checkout,
            // several trips) every booking has a row with this id, and the first
            // is the booking the gateway charged.
            "SELECT * FROM {$table} WHERE transaction_id = %s ORDER BY id ASC LIMIT 1",
            sanitize_text_field($transactionId)
        );

        return $this->wpdb->get_row($query) ?: null;
    }

    /**
     * Create a new payment
     * 
     * @param array $data Payment data
     * @return int Payment ID on success
     * @throws \Exception on failure
     */
    public function create(array $data): int
    {
        $table = $this->getTableName();

        $insertData = $this->preparePaymentData($data);
        $insertData['created_at'] = current_time('mysql');

        $result = $this->wpdb->insert($table, $insertData);

        if ($result === false) {
            throw new \Exception('Failed to create payment: ' . $this->wpdb->last_error);
        }

        return $this->wpdb->insert_id;
    }

    /**
     * Update a payment
     * 
     * @param int   $id   Payment ID
     * @param array $data Payment data to update
     * @return bool
     */
    public function update(int $id, array $data): bool
    {
        $table = $this->getTableName();

        $updateData = $this->preparePaymentData($data);

        $result = $this->wpdb->update(
            $table,
            $updateData,
            ['id' => $id],
            null,
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Update payment status
     * 
     * @param int    $id     Payment ID
     * @param string $status New status
     * @return bool
     */
    public function updateStatus(int $id, string $status): bool
    {
        $table = $this->getTableName();

        $data = ['status' => sanitize_text_field($status)];

        if ($status === 'completed') {
            $data['processed_at'] = current_time('mysql');
        }

        $result = $this->wpdb->update($table, $data, ['id' => $id]);

        return $result !== false;
    }

    /**
     * Delete a payment
     * 
     * @param int $id Payment ID
     * @return bool
     */
    public function delete(int $id): bool
    {
        $table = $this->getTableName();

        $result = $this->wpdb->delete($table, ['id' => $id], ['%d']);

        return $result !== false;
    }

    /**
     * Get total paid amount for a booking
     * 
     * @param int $bookingId Booking ID
     * @return float
     */
    public function getTotalPaidForBooking(int $bookingId): float
    {
        $totals = $this->getBookingPaymentTotals($bookingId);

        // Never hand back a negative "amount paid": amount_due is derived from
        // it as total - paid, so a negative would report MORE outstanding than
        // the trip costs. getBookingPaymentTotals() keeps the unclamped figure
        // for anyone who needs to see an over-refund.
        return max(0.0, $totals['net']);
    }

    /**
     * The payment ledger for one booking: what came in, what went back out, and
     * the net of the two.
     *
     * Refunds exist in two shapes in the wild and this counts both exactly once.
     *
     * A refund recorded by {@see \Yatra\Services\PaymentService::processRefund()}
     * writes a separate negative row of payment_type 'refund'. Older versions
     * ALSO flipped the original payment to status 'refunded' — so the money was
     * removed twice over: once by the negative row, and again because the
     * original dropped out of a "status = completed" sum. A payment of 1000 with
     * a 150 refund came out as -150 instead of 850, which then reported more
     * outstanding than the booking's total and reset the payment status to
     * pending.
     *
     * A payment an operator simply marked 'refunded' by hand has no negative row
     * at all, and there the only record of the reversal IS that status — so it
     * must stay out of the total. The two cases are told apart by whether the
     * booking has any refund rows to do the subtracting.
     *
     * Known limit, on historical data only: refund rows carry no link to the
     * payment they reverse, so a booking that has BOTH a hand-flipped payment
     * (no refund row) and a separately recorded refund cannot be resolved from
     * the aggregate — the hand-flipped amount is added back as though a refund
     * row existed for it, and the net reads high by that amount. It errs
     * towards showing money as still held rather than silently losing it, and
     * the refund guard in PaymentService::processRefund() still prevents
     * sending back more than came in. New data cannot reach this state: a
     * refund is now always its own row and the original is never flipped.
     *
     * payment_type is a nullable column, and in SQL `NULL <> 'refund'` is NULL
     * rather than true — so a row that predates the column being populated
     * would drop out of the money-in total altogether and under-report what the
     * customer had paid. COALESCE to the column's own default ('initial') keeps
     * those rows counted, which is what the previous status-only sum did.
     *
     * @return array{successful: float, refunded: float, reversed: float, net: float}
     *     reversed is the total on payments whose own status says refunded; it
     *     lets a caller tell "nothing was ever paid" apart from "it was paid and
     *     sent back" even where no refund row exists.
     */
    public function getBookingPaymentTotals(int $bookingId): array
    {
        $table = $this->getTableName();

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN COALESCE(payment_type, 'initial') <> 'refund' AND status IN ('completed', 'paid') THEN amount ELSE 0 END), 0) AS settled,
                COALESCE(SUM(CASE WHEN COALESCE(payment_type, 'initial') <> 'refund' AND status = 'refunded' THEN amount ELSE 0 END), 0) AS reversed,
                COALESCE(SUM(CASE WHEN payment_type = 'refund' AND status IN ('completed', 'paid') THEN ABS(amount) ELSE 0 END), 0) AS refunded
             FROM {$table}
             WHERE booking_id = %d",
            $bookingId
        ));

        $settled  = round((float) ($row->settled ?? 0), 2);
        $reversed = round((float) ($row->reversed ?? 0), 2);
        $refunded = round((float) ($row->refunded ?? 0), 2);

        // The money on a flipped original did arrive; its matching refund row is
        // what takes it back again. With no refund row on the booking there is
        // nothing to take it back, so the status is the whole record and the
        // amount stays excluded.
        $successful = $refunded > 0 ? round($settled + $reversed, 2) : $settled;

        return [
            'successful' => $successful,
            'refunded' => $refunded,
            'reversed' => $reversed,
            'net' => round($successful - $refunded, 2),
        ];
    }

    /**
     * Get payment statistics
     * 
     * @return array
     */
    public function getStats(): array
    {
        $table = $this->getTableName();

        // Total by status
        $statusStats = $this->wpdb->get_results(
            "SELECT status, COUNT(*) as count, SUM(amount) as total_amount 
             FROM {$table} GROUP BY status",
            OBJECT_K
        );

        // By gateway
        $gatewayStats = $this->wpdb->get_results(
            "SELECT gateway, COUNT(*) as count, SUM(amount) as total_amount 
             FROM {$table} WHERE status = 'completed' GROUP BY gateway",
            OBJECT_K
        );

        // This month
        $thisMonth = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT COUNT(*) as count, SUM(amount) as total_amount 
             FROM {$table} WHERE status = 'completed' AND created_at >= %s",
            date('Y-m-01 00:00:00')
        ));

        return [
            'by_status' => $statusStats,
            'by_gateway' => $gatewayStats,
            'this_month' => [
                'count' => (int) ($thisMonth->count ?? 0),
                'total_amount' => (float) ($thisMonth->total_amount ?? 0),
            ],
        ];
    }

    /**
     * Flat counts for admin list toolbar (matches payment status filter keys).
     *
     * @return array{all:int,completed:int,pending:int,partial:int,failed:int,refunded:int,cancelled:int}
     */
    public function getAdminStatusCounts(): array
    {
        $table = $this->getTableName();
        $rows = $this->wpdb->get_results(
            "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status",
            ARRAY_A
        ) ?: [];

        $out = [
            'all' => 0,
            'completed' => 0,
            'pending' => 0,
            'partial' => 0,
            'failed' => 0,
            'refunded' => 0,
            'cancelled' => 0,
        ];

        foreach ($rows as $row) {
            $status = isset($row['status']) ? (string) $row['status'] : '';
            $c = isset($row['c']) ? (int) $row['c'] : 0;
            $out['all'] += $c;
            if ($status !== '' && array_key_exists($status, $out)) {
                $out[$status] = $c;
            }
        }

        return $out;
    }

    /**
     * Prepare payment data for insert/update
     * 
     * @param array $data Raw data
     * @return array Sanitized data
     */
    private function preparePaymentData(array $data): array
    {
        $prepared = [];

        if (array_key_exists('booking_id', $data)) {
            $prepared['booking_id'] = (int) $data['booking_id'];
        }

        if (array_key_exists('customer_id', $data) && $this->hasCustomerColumn()) {
            $prepared['customer_id'] = $data['customer_id'] !== null ? (int) $data['customer_id'] : null;
        }

        if (array_key_exists('transaction_id', $data)) {
            $prepared['transaction_id'] = sanitize_text_field((string) $data['transaction_id']);
        }

        if (array_key_exists('gateway', $data)) {
            $prepared['gateway'] = sanitize_text_field((string) $data['gateway']);
        }

        if (array_key_exists('amount', $data)) {
            $prepared['amount'] = (float) $data['amount'];
        }

        if (array_key_exists('currency', $data)) {
            $prepared['currency'] = sanitize_text_field((string) $data['currency']);
        }

        if (array_key_exists('status', $data)) {
            $prepared['status'] = sanitize_text_field((string) $data['status']);
        }

        if (array_key_exists('payment_type', $data)) {
            $prepared['payment_type'] = sanitize_text_field((string) $data['payment_type']);
        }

        if (array_key_exists('gateway_response', $data)) {
            $prepared['gateway_response'] = is_string($data['gateway_response']) 
                ? $data['gateway_response'] 
                : wp_json_encode($data['gateway_response']);
        }

        if (array_key_exists('notes', $data)) {
            $prepared['notes'] = sanitize_textarea_field((string) $data['notes']);
        }

        if (array_key_exists('meta', $data)) {
            $prepared['meta'] = is_string($data['meta'])
                ? $data['meta']
                : wp_json_encode($data['meta']);
        }

        if (array_key_exists('processed_at', $data) && $data['processed_at']) {
            $prepared['processed_at'] = sanitize_text_field($data['processed_at']);
        }

        return $prepared;
    }
}
