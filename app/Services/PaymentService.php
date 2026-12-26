<?php

declare(strict_types=1);

namespace Yatra\Services;

use Yatra\Repositories\PaymentRepository;
use Yatra\Repositories\PaymentNoteRepository;
use Yatra\Repositories\BookingRepository;

/**
 * Payment Service
 * 
 * Contains business logic for payments.
 * 
 * @package Yatra\Services
 */
class PaymentService
{
    private PaymentRepository $paymentRepository;
    private BookingRepository $bookingRepository;
    private PaymentNoteRepository $noteRepository;

    public function __construct()
    {
        $this->paymentRepository = new PaymentRepository();
        $this->bookingRepository = new BookingRepository();
        $this->noteRepository = new PaymentNoteRepository();
    }

    /**
     * A payment's note history, oldest first.
     *
     * The payments table's own single `notes` column is included as the first
     * entry when it holds anything, so a note recorded before there was a
     * history — including the reason stored against a refund — is not lost from
     * the view. It is marked `legacy` because there is no author or timestamp
     * for it: the column never recorded either.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPaymentNotes(int $paymentId): array
    {
        $payment = $this->paymentRepository->find($paymentId);

        if (!$payment) {
            return [];
        }

        $entries = [];
        $legacy = trim((string) ($payment->notes ?? ''));

        if ($legacy !== '') {
            $entries[] = [
                'id' => 0,
                'note' => $legacy,
                'author_id' => null,
                'author_name' => '',
                'created_at' => (string) ($payment->created_at ?? ''),
                'legacy' => true,
            ];
        }

        foreach ($this->noteRepository->findByPaymentId($paymentId) as $row) {
            $entries[] = [
                'id' => (int) $row->id,
                'note' => (string) $row->note,
                'author_id' => $row->author_id !== null ? (int) $row->author_id : null,
                'author_name' => (string) ($row->author_name ?? ''),
                'created_at' => (string) $row->created_at,
                'legacy' => false,
            ];
        }

        return $entries;
    }

    /**
     * Add a note to a payment's history.
     *
     * Deliberately additive: the payment's own `notes` column is never
     * rewritten, so nothing that was already recorded is overwritten or lost —
     * which is the whole point of keeping a history rather than one field.
     *
     * @return array{success: bool, message: string, notes?: array<int, array<string, mixed>>}
     */
    public function addPaymentNote(int $paymentId, string $note): array
    {
        $note = trim($note);

        if ($note === '') {
            return ['success' => false, 'message' => __('Please write a note before saving.', 'yatra')];
        }

        $payment = $this->paymentRepository->find($paymentId);

        if (!$payment) {
            return ['success' => false, 'message' => __('Payment not found.', 'yatra')];
        }

        if (!$this->noteRepository->tableExists()) {
            return [
                'success' => false,
                'message' => __('Payment notes are not available yet. Open any Yatra admin page once and try again.', 'yatra'),
            ];
        }

        $noteId = $this->noteRepository->add(
            $paymentId,
            $note,
            (int) ($payment->booking_id ?? 0)
        );

        if ($noteId <= 0) {
            return ['success' => false, 'message' => __('Failed to save the note.', 'yatra')];
        }

        return [
            'success' => true,
            'message' => __('Note added.', 'yatra'),
            'notes' => $this->getPaymentNotes($paymentId),
        ];
    }

    /**
     * Get paginated payments
     * 
     * @param array $filters Filters
     * @return array
     */
    public function getPayments(array $filters = []): array
    {
        // The method filter offers one entry per method (see getPaymentMethodOptions()),
        // so match every stored spelling of it — otherwise picking "Bank Transfer"
        // would miss checkout payments stored as "bank_transfer".
        $gateway = is_string($filters['gateway'] ?? null) ? trim($filters['gateway']) : '';
        if ($gateway !== '') {
            $key = self::gatewayKey($gateway);
            $matches = array_values(array_filter(
                $this->paymentRepository->getDistinctGateways(),
                static function (string $stored) use ($key): bool {
                    return self::gatewayKey($stored) === $key;
                }
            ));
            if ($matches !== []) {
                unset($filters['gateway']);
                $filters['gateway_in'] = $matches;
            }
        }

        $result = $this->paymentRepository->paginate($filters);

        $result['data'] = array_map([$this, 'formatPayment'], $result['data']);

        return $result;
    }

    /**
     * Get single payment
     * 
     * @param int $id Payment ID
     * @return array|null
     */
    public function getPayment(int $id): ?array
    {
        $payment = $this->paymentRepository->findWithBooking($id);

        if (!$payment) {
            return null;
        }

        return $this->formatPayment($payment);
    }

    /**
     * Get payments for a booking
     * 
     * @param int $bookingId Booking ID
     * @return array
     */
    public function getBookingPayments(int $bookingId): array
    {
        $payments = $this->paymentRepository->findByBookingId($bookingId);

        return array_map([$this, 'formatPayment'], $payments);
    }

    /**
     * Create a new payment
     * 
     * @param array $data Payment data
     * @return array {success: bool, payment_id?: int, message: string}
     */
    public function createPayment(array $data): array
    {
        // Validate booking exists
        $booking = $this->bookingRepository->find((int) $data['booking_id']);

        if (!$booking) {
            return ['success' => false, 'message' => __('Booking not found.', 'yatra')];
        }

        // The payments table's status column is an enum; a value outside it
        // (the admin form used to offer "partial") was stored as '' on lenient
        // MySQL and rejected outright on strict mode — either way the payment
        // never counted towards the booking. Refuse it up front instead.
        $data = self::normalizeStatus($data);
        if (isset($data['status']) && !self::isValidStatus($data['status'])) {
            return ['success' => false, 'message' => __('Invalid status.', 'yatra')];
        }

        // A payment recorded by hand carries no currency, and both the payments and
        // bookings tables declare `currency char(3) DEFAULT 'USD'` — so on a Euro
        // store a manual payment was saved as USD and listed with a dollar sign
        // beside correctly-formatted euro rows.
        //
        // The store currency is the source of truth here, not the booking's own
        // column: that column is only written when a caller passes it, so it silently
        // inherits the same 'USD' default and would just propagate the wrong value.
        // Multi-currency is not a shipped feature, so every amount is in the store
        // currency by definition.
        if (empty($data['currency'])) {
            $data['currency'] = SettingsService::getCurrency();
        }

        // Create payment
        $paymentId = $this->paymentRepository->create($data);

        if (!$paymentId) {
            return ['success' => false, 'message' => __('Failed to create payment.', 'yatra')];
        }

        // Update booking amount paid (also refreshes amount_due + payment_status,
        // so the notification below picks the correct part/full template).
        $totalPaid = $this->paymentRepository->getTotalPaidForBooking((int) $data['booking_id']);
        $this->bookingRepository->updateAmountPaid((int) $data['booking_id'], $totalPaid);

        // A payment recorded as completed is money actually received: dispatch
        // it exactly like a gateway capture (emails + payment.received /
        // payment.partial_received automations, webhooks, …). Pending / failed /
        // refunded records are bookkeeping only.
        if (($data['status'] ?? '') === 'completed') {
            // Recording the payment is the operator confirming they received
            // it: a pending booking now paid in full is confirmed under the
            // same Auto-Confirm rule as online payments ('online' or 'all';
            // never with 'none').
            $this->confirmIfSettled((int) $data['booking_id']);
            $this->dispatchPaymentCompleted((int) $paymentId, $data);
        }

        return [
            'success' => true,
            'payment_id' => $paymentId,
            'message' => __('Payment recorded successfully.', 'yatra'),
        ];
    }

    private function confirmIfSettled(int $bookingId): void
    {
        $booking = $this->bookingRepository->find($bookingId);
        if (!$booking || (string) ($booking->status ?? '') !== 'pending' || (float) ($booking->amount_due ?? 1) > 0.009) {
            return;
        }
        if (!function_exists('yatra_should_confirm_booking_on_payment') || !\yatra_should_confirm_booking_on_payment(true, $bookingId)) {
            return;
        }
        $this->bookingRepository->update($bookingId, ['status' => 'confirmed', 'confirmed_at' => current_time('mysql')]);
        if (function_exists('yatra_trigger_booking_confirmed')) {
            \yatra_trigger_booking_confirmed($bookingId, 'pending', true);
        }
    }

    /**
     * Statuses the payments table accepts (its `status` enum).
     */
    public static function isValidStatus(string $status): bool
    {
        return in_array($status, ['pending', 'completed', 'failed', 'refunded', 'cancelled'], true);
    }

    /**
     * A null / blank status means "not specified": drop the key so the table
     * default (create) or the current value (update) applies, instead of the
     * repository writing '' into the enum column. Otherwise lower-case it.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function normalizeStatus(array $data): array
    {
        if (!array_key_exists('status', $data)) {
            return $data;
        }
        $status = strtolower(trim((string) $data['status']));
        if ($status === '') {
            unset($data['status']);
        } else {
            $data['status'] = $status;
        }

        return $data;
    }

    /**
     * Fire `yatra_payment_completed` for a manually recorded payment.
     *
     * Same action and array payload the gateways fire after a capture, so the
     * existing listeners do the rest: core sends the customer/admin "payment
     * received" emails (NotificationHooks), Pro Email Automation fires
     * `payment.partial_received` or `payment.received` from the booking's
     * remaining balance, webhooks / WhatsApp deliver the matching event, and
     * Scheduled Payments retires pending charges when this settles the balance.
     * Called only when a payment BECOMES completed, never on a re-save, so
     * nothing is sent twice. The pre-existing `yatra_send_manual_payment_emails`
     * filter still lets an operator keep the emails off; the event itself is
     * always fired.
     *
     * @param array<string, mixed> $data The payment row (or the create payload).
     */
    private function dispatchPaymentCompleted(int $paymentId, array $data): void
    {
        $bookingId = (int) ($data['booking_id'] ?? 0);
        if ($bookingId <= 0) {
            return;
        }

        $sendEmails = (bool) apply_filters('yatra_send_manual_payment_emails', true, $bookingId, $data);
        $gateway = (string) ($data['gateway'] ?? ($data['payment_method'] ?? ''));

        do_action('yatra_payment_completed', [
            'booking_id' => $bookingId,
            'payment_id' => $paymentId,
            'amount' => (float) ($data['amount'] ?? 0),
            'currency' => (string) ($data['currency'] ?? SettingsService::getCurrency()),
            'gateway' => $gateway,
            'payment_method' => $gateway,
            'transaction_id' => (string) ($data['transaction_id'] ?? ''),
            'source' => 'manual',
            'send_emails' => $sendEmails,
        ]);
    }

    /**
     * Update a payment
     * 
     * @param int   $id   Payment ID
     * @param array $data Payment data
     * @return array {success: bool, message: string}
     */
    public function updatePayment(int $id, array $data): array
    {
        $payment = $this->paymentRepository->find($id);

        if (!$payment) {
            return ['success' => false, 'message' => __('Payment not found.', 'yatra')];
        }

        $data = self::normalizeStatus($data);
        if (isset($data['status']) && !self::isValidStatus($data['status'])) {
            return ['success' => false, 'message' => __('Invalid status.', 'yatra')];
        }

        $updated = $this->paymentRepository->update($id, $data);

        if (!$updated) {
            return ['success' => false, 'message' => __('Failed to update payment.', 'yatra')];
        }

        // Recalculate booking amount paid
        $totalPaid = $this->paymentRepository->getTotalPaidForBooking((int) $payment->booking_id);
        $this->bookingRepository->updateAmountPaid((int) $payment->booking_id, $totalPaid);

        // Edited from pending/failed/… to completed → the money has now been
        // received; dispatch once, on that transition only.
        $wasCompleted = (string) ($payment->status ?? '') === 'completed';
        $isCompleted = (string) ($data['status'] ?? $payment->status ?? '') === 'completed';
        if ($isCompleted && !$wasCompleted) {
            $updatedRow = $this->paymentRepository->find($id);
            $this->dispatchPaymentCompleted($id, $updatedRow ? (array) $updatedRow : array_merge((array) $payment, $data));
        }

        return [
            'success' => true,
            'message' => __('Payment updated successfully.', 'yatra'),
        ];
    }

    /**
     * Update payment status
     * 
     * @param int    $id     Payment ID
     * @param string $status New status
     * @return array {success: bool, message: string}
     */
    public function updateStatus(int $id, string $status): array
    {
        $validStatuses = ['pending', 'completed', 'failed', 'refunded', 'cancelled'];

        if (!in_array($status, $validStatuses, true)) {
            return ['success' => false, 'message' => __('Invalid status.', 'yatra')];
        }

        $payment = $this->paymentRepository->find($id);

        if (!$payment) {
            return ['success' => false, 'message' => __('Payment not found.', 'yatra')];
        }

        $updated = $this->paymentRepository->updateStatus($id, $status);

        if (!$updated) {
            return ['success' => false, 'message' => __('Failed to update status.', 'yatra')];
        }

        // Marking a payment refunded by hand reverses money just as a recorded
        // refund does, so the booking's status has to follow — otherwise a fully
        // reversed booking reads as 'pending', which is what a booking that
        // never paid at all reads as.
        $this->syncBookingPaymentState((int) $payment->booking_id);

        // "Mark as Completed" on a pending payment = the money arrived.
        if ($status === 'completed' && (string) ($payment->status ?? '') !== 'completed') {
            $this->dispatchPaymentCompleted($id, (array) $payment);
        }

        return [
            'success' => true,
            'message' => sprintf(
                /* translators: %s: new payment status. */
                __('Payment status updated to %s.', 'yatra'),
                $status
            ),
        ];
    }

    /**
     * Delete a payment
     * 
     * @param int $id Payment ID
     * @return array {success: bool, message: string}
     */
    public function deletePayment(int $id): array
    {
        $payment = $this->paymentRepository->find($id);

        if (!$payment) {
            return ['success' => false, 'message' => __('Payment not found.', 'yatra')];
        }

        $bookingId = (int) $payment->booking_id;

        $deleted = $this->paymentRepository->delete($id);

        if (!$deleted) {
            return ['success' => false, 'message' => __('Failed to delete payment.', 'yatra')];
        }

        // Recalculate booking amount paid
        $totalPaid = $this->paymentRepository->getTotalPaidForBooking($bookingId);
        $this->bookingRepository->updateAmountPaid($bookingId, $totalPaid);

        return [
            'success' => true,
            'message' => __('Payment deleted successfully.', 'yatra'),
        ];
    }

    /**
     * Get payment statistics
     * 
     * @return array
     */
    public function getStats(): array
    {
        return $this->paymentRepository->getStats();
    }

    /**
     * Admin toolbar: counts per payment status.
     */
    public function getAdminStatusCounts(): array
    {
        return $this->paymentRepository->getAdminStatusCounts();
    }

    /**
     * Process refund
     * 
     * @param int    $paymentId Payment ID to refund
     * @param float  $amount    Refund amount (optional, full refund if not provided)
     * @param string $reason    Refund reason
     * @return array {success: bool, refund_id?: int, message: string}
     *
     * Record a refund against a payment. With $throughGateway the money is
     * first sent back through the payment's gateway (PayPal, Stripe, …) and
     * the refund is recorded only if the gateway accepted it.
     */
    public function processRefund(int $paymentId, ?float $amount = null, string $reason = '', bool $throughGateway = false): array
    {
        $payment = $this->paymentRepository->find($paymentId);

        if (!$payment) {
            return ['success' => false, 'message' => __('Payment not found.', 'yatra')];
        }

        if ($payment->status !== 'completed') {
            return ['success' => false, 'message' => __('Only completed payments can be refunded.', 'yatra')];
        }

        $refundAmount = round((float) ($amount ?? $payment->amount), 2);

        if ($refundAmount <= 0) {
            return ['success' => false, 'message' => __('Refund amount must be greater than zero.', 'yatra')];
        }

        if ($refundAmount > round((float) $payment->amount, 2)) {
            return ['success' => false, 'message' => __('Refund amount exceeds payment amount.', 'yatra')];
        }

        // The original payment is no longer flipped to 'refunded' (see below),
        // so "already refunded?" can no longer be inferred from its status.
        // Guard on the booking's ledger instead: you can never send back more
        // than came in, however the refunds are split across payments. Refund
        // rows carry no link to the payment they reverse, so this is the
        // strongest guarantee available — and it is the one that matters.
        $bookingId = (int) $payment->booking_id;

        // One refund at a time per booking: two tabs (or a retried request)
        // must not both pass the "how much is left?" check below and both
        // send money through the gateway.
        global $wpdb;
        $lockName = 'yatra_refund_' . $bookingId;
        $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lockName)) === '1';
        if (!$locked) {
            return ['success' => false, 'message' => __('Another refund on this booking is being processed. Try again in a moment.', 'yatra')];
        }

        try {
            $refundable = $this->refundableAmount($bookingId);

            if ($refundAmount > $refundable) {
                return [
                    'success' => false,
                    'message' => $refundable > 0
                        ? sprintf(
                            /* translators: %s: the largest amount still available to refund, already formatted with the site currency. */
                            __('That is more than remains to be refunded on this booking (%s).', 'yatra'),
                            \Yatra\Helpers\FormatHelper::formatPrice(
                                $refundable,
                                (string) ($payment->currency ?: \Yatra\Services\SettingsService::getCurrency())
                            )
                        )
                        : __('Everything received on this booking has already been refunded.', 'yatra'),
                ];
            }

            $gateway = null;
            if ($throughGateway) {
                $gateway = self::refundGatewayFor($payment);
                if ($gateway === null) {
                    return ['success' => false, 'message' => __('This payment cannot be refunded through its payment provider. Send the money back yourself and record the refund.', 'yatra')];
                }
            }

            // The refund row is written BEFORE any money moves. Through a
            // gateway it starts as 'pending' — which already counts against
            // what is left to refund, so a second click can't send it again —
            // and is completed (or removed) once the gateway has answered.
            $refundData = [
                'booking_id' => $bookingId,
                'gateway' => $payment->gateway,
                'amount' => -$refundAmount, // Negative for refund
                'currency' => $payment->currency,
                'status' => $throughGateway ? 'pending' : 'completed',
                'payment_type' => 'refund',
                'notes' => $reason,
            ];
            $refundId = $this->paymentRepository->create($refundData);
            if (!$refundId) {
                return ['success' => false, 'message' => __('Failed to process refund.', 'yatra')];
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }

        $gatewayRefundId = '';
        $gatewayPending = false;
        if ($throughGateway && $gateway !== null) {
            // Stable for this refund row: a retried HTTP call can't refund twice.
            self::$currentRefundKey = 'yatra-refund-' . $refundId;
            try {
                $result = $gateway->processRefund((string) $payment->transaction_id, $refundAmount);
            } catch (\Throwable $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            } finally {
                self::$currentRefundKey = '';
            }
            if (empty($result['success'])) {
                $this->paymentRepository->delete((int) $refundId);
                $error = (string) ($result['error'] ?? $result['message'] ?? '');

                return [
                    'success' => false,
                    'message' => sprintf(
                        /* translators: 1: payment provider name, 2: its error message. */
                        __('%1$s refused the refund: %2$s Nothing was recorded.', 'yatra'),
                        \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance()->resolveGatewayTitle((string) $payment->gateway),
                        $error !== '' ? rtrim($error, '.') . '.' : __('unknown error.', 'yatra')
                    ),
                ];
            }
            $gatewayRefundId = (string) ($result['refund_id'] ?? '');
            // Still being processed by the provider (e.g. a bank refund): keep
            // the row pending so the booking isn't marked refunded too early.
            $gatewayPending = !empty($result['pending']);
            $this->paymentRepository->update((int) $refundId, array_filter([
                'status' => $gatewayPending ? 'pending' : 'completed',
                'transaction_id' => $gatewayRefundId !== '' ? $gatewayRefundId : null,
            ], static function ($v) {
                return $v !== null;
            }));
        }

        // The original payment deliberately keeps its 'completed' status. It did
        // succeed, and the negative row above is the record of the money going
        // back — flipping it as well removed the same money twice from every
        // total derived from the ledger, and destroyed the only evidence of what
        // had been successfully collected. Keeping both rows is also what lets
        // "total received" and "total refunded" be reported separately, and lets
        // a second partial refund be taken against the same payment.
        $this->syncBookingPaymentState($bookingId);

        if ($throughGateway) {
            /**
             * A refund was sent back through the payment's gateway and recorded.
             *
             * @param int    $refundId        Refund row in the payments ledger.
             * @param object $payment         The original payment.
             * @param float  $refundAmount
             * @param string $gatewayRefundId The gateway's id for the refund.
             */
            do_action('yatra_gateway_refund_completed', (int) $refundId, $payment, $refundAmount, $gatewayRefundId);
        }

        return [
            'success' => true,
            'refund_id' => $refundId,
            'through_gateway' => $throughGateway,
            'pending' => $gatewayPending,
            'message' => $throughGateway
                ? ($gatewayPending
                    ? __('Refund requested. The payment provider is still processing it; it is recorded as pending.', 'yatra')
                    : __('Refund sent to the customer and recorded.', 'yatra'))
                : __('Refund processed successfully.', 'yatra'),
        ];
    }

    /**
     * Record a refund (or chargeback) the payment provider reports, typically
     * one made in the provider's own dashboard. Before 3.3.5 such refunds never
     * reached Yatra, so the booking stayed "paid" and its balance was wrong.
     *
     * Safe to call more than once for the same refund, and for refunds Yatra
     * itself sent: those carry Yatra's key ($yatraKey, "yatra-refund-<row id>")
     * or are already stored under the provider's refund id.
     *
     * Never guesses: when the payment is unknown, is split across several
     * bookings (one checkout for several trips), is in another currency, or the
     * amount is more than is left to refund, nothing is written.
     *
     * @param string $gatewayId      Gateway id the original payment was made with.
     * @param string $paymentTxnId   The provider's id of the original payment (as stored).
     * @param string $refundTxnId    The provider's id of the refund.
     * @param float  $amount         Refunded amount (positive, in major units).
     * @param string $currency       ISO currency of the refund.
     * @param string $reason         Note for the ledger.
     * @param string $yatraKey       Yatra's own refund key echoed back by the provider, if any.
     * @return array{success: bool, status: string, refund_id?: int}
     * @since 3.3.5
     */
    public function recordGatewayRefund(string $gatewayId, string $paymentTxnId, string $refundTxnId, float $amount, string $currency, string $reason = '', string $yatraKey = ''): array
    {
        $refundTxnId = trim($refundTxnId);
        if ($refundTxnId === '') {
            return $this->recordGatewayRefundUnlocked($gatewayId, $paymentTxnId, $refundTxnId, $amount, $currency, $reason, $yatraKey);
        }

        // Providers can send two notices for one refund at the same moment
        // (Stripe charge.refunded + refund.created, PayPal webhook + IPN).
        // Both would pass the "already recorded?" check below before either
        // stored the refund id, and a partial refund was then counted twice.
        // One notice per provider refund id at a time; the second then finds
        // the first one's row.
        global $wpdb;
        $lockName = 'yatra_gw_refund_' . md5($gatewayId . '|' . $refundTxnId);
        $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lockName)) === '1';
        if (!$locked) {
            return ['success' => false, 'status' => 'busy'];
        }
        try {
            return $this->recordGatewayRefundUnlocked($gatewayId, $paymentTxnId, $refundTxnId, $amount, $currency, $reason, $yatraKey);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    /**
     * recordGatewayRefund() body, run under its per-refund lock.
     *
     * @return array{success: bool, status: string, refund_id?: int}
     */
    private function recordGatewayRefundUnlocked(string $gatewayId, string $paymentTxnId, string $refundTxnId, float $amount, string $currency, string $reason, string $yatraKey): array
    {
        global $wpdb;
        $table = \Yatra\Database\Tables\BookingPaymentsTable::getTableName();
        $amount = round($amount, 2);
        $paymentTxnId = trim($paymentTxnId);
        $refundTxnId = trim($refundTxnId);

        // A refund Yatra sent itself: settle its own row instead of adding one.
        if (preg_match('/^yatra-refund-(\d+)$/', $yatraKey, $m)) {
            $own = $this->paymentRepository->find((int) $m[1]);
            if ($own && (string) ($own->payment_type ?? '') === 'refund') {
                $update = ['status' => 'completed'];
                if ($refundTxnId !== '' && trim((string) ($own->transaction_id ?? '')) === '') {
                    $update['transaction_id'] = $refundTxnId;
                }
                if ((string) ($own->status ?? '') !== 'completed') {
                    $this->paymentRepository->update((int) $own->id, $update);
                    $this->syncBookingPaymentState((int) $own->booking_id);
                }

                return ['success' => true, 'status' => 'own_refund', 'refund_id' => (int) $own->id];
            }
        }

        if ($refundTxnId !== '') {
            $known = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE transaction_id = %s AND payment_type = 'refund' LIMIT 1",
                $refundTxnId
            ));
            if ($known > 0) {
                return ['success' => true, 'status' => 'already_recorded', 'refund_id' => $known];
            }
        }

        if ($paymentTxnId === '' || $amount <= 0) {
            return ['success' => false, 'status' => 'missing_data'];
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE transaction_id = %s AND COALESCE(payment_type, 'initial') <> 'refund' AND status = 'completed' ORDER BY id ASC",
            $paymentTxnId
        )) ?: [];
        if ($rows === []) {
            return ['success' => false, 'status' => 'payment_not_found'];
        }
        if (\count($rows) > 1) {
            // One charge paid several bookings: which one was refunded is the operator's call.
            do_action('yatra_gateway_refund_needs_review', $rows, $refundTxnId, $amount, $currency, $gatewayId);

            return ['success' => false, 'status' => 'split_payment'];
        }
        $payment = $rows[0];
        if ((string) ($payment->gateway ?? '') !== $gatewayId) {
            return ['success' => false, 'status' => 'gateway_mismatch'];
        }
        if ($currency !== '' && (string) ($payment->currency ?? '') !== ''
            && strtoupper($currency) !== strtoupper((string) $payment->currency)) {
            return ['success' => false, 'status' => 'currency_mismatch'];
        }

        // The operator may already have typed this refund in by hand (Record
        // refund, no provider id) after refunding in the provider's dashboard.
        // Recording it again counted the money back twice, so the provider's
        // notice claims that row instead: same booking and gateway, same
        // amount, no provider id yet, made in the last 60 days. Only when the
        // notice carries the provider's refund id (the claimed row then has it,
        // so it is never claimed twice) and the booking has this one charge
        // on the gateway (with several, the hand-typed row may belong to
        // another charge, and a genuine second refund must not be absorbed).
        $chargesOnGateway = $refundTxnId === '' ? 0 : (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE booking_id = %d AND gateway = %s AND status = 'completed'
               AND COALESCE(payment_type, 'initial') <> 'refund'",
            (int) $payment->booking_id,
            (string) $payment->gateway
        ));
        $manual = $chargesOnGateway !== 1 ? 0 : (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE booking_id = %d AND payment_type = 'refund' AND status = 'completed'
               AND gateway = %s AND ABS(ABS(amount) - %f) < 0.005
               AND (transaction_id IS NULL OR transaction_id = '')
               AND created_at >= %s
             ORDER BY id DESC LIMIT 1",
            (int) $payment->booking_id,
            (string) $payment->gateway,
            $amount,
            gmdate('Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS)
        ));
        if ($manual > 0) {
            $this->paymentRepository->update($manual, ['transaction_id' => $refundTxnId]);

            return ['success' => true, 'status' => 'matched_manual', 'refund_id' => $manual];
        }

        $result = $this->processRefund((int) $payment->id, $amount, $reason, false);
        if (empty($result['success'])) {
            return ['success' => false, 'status' => 'not_refundable'];
        }
        $refundRowId = (int) ($result['refund_id'] ?? 0);
        if ($refundRowId > 0 && $refundTxnId !== '') {
            $this->paymentRepository->update($refundRowId, ['transaction_id' => $refundTxnId]);
        }

        /**
         * A refund made at the payment provider was recorded in Yatra.
         *
         * @param int    $refundRowId Refund row in the payments ledger.
         * @param object $payment     The original payment.
         * @param float  $amount
         * @param string $refundTxnId The provider's refund id.
         */
        do_action('yatra_gateway_refund_recorded', $refundRowId, $payment, $amount, $refundTxnId);

        return ['success' => true, 'status' => 'recorded', 'refund_id' => $refundRowId];
    }

    /** Idempotency key of the gateway refund being sent right now ('' otherwise). */
    private static string $currentRefundKey = '';

    /**
     * For gateways: a key to send with the refund API call so a retried
     * request can't refund twice ('' when called outside a Yatra refund).
     *
     * @since 3.2.0
     */
    public static function currentRefundIdempotencyKey(): string
    {
        return self::$currentRefundKey;
    }

    /**
     * What is left to refund on a booking: received minus refunded, minus
     * gateway refunds still pending.
     */
    private function refundableAmount(int $bookingId): float
    {
        global $wpdb;
        $totals = $this->paymentRepository->getBookingPaymentTotals($bookingId);
        $table = \Yatra\Database\Tables\BookingPaymentsTable::getTableName();
        $pending = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(ABS(amount)), 0) FROM {$table} WHERE booking_id = %d AND payment_type = 'refund' AND status = 'pending'",
            $bookingId
        ));

        return round($totals['successful'] - $totals['refunded'] - $pending, 2);
    }

    /**
     * The gateway that can send this payment's money back, or null.
     *
     * @param object $payment Payments ledger row.
     */
    public static function refundGatewayFor(object $payment): ?\Yatra\PaymentGateways\PaymentGatewayInterface
    {
        if ((string) ($payment->status ?? '') !== 'completed' || (float) ($payment->amount ?? 0) <= 0
            || trim((string) ($payment->transaction_id ?? '')) === '' || (string) ($payment->payment_type ?? '') === 'refund') {
            return null;
        }
        $gateway = \Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance()->get((string) ($payment->gateway ?? ''));
        if (!$gateway || !method_exists($gateway, 'canRefundThroughGateway') || !$gateway->canRefundThroughGateway()) {
            return null;
        }

        return $gateway;
    }

    /**
     * Push the booking's stored money columns back in step with its payment
     * ledger: amount_paid, amount_due and payment_status.
     *
     * updateAmountPaid() alone decides the status from the amount only, which
     * reads a fully refunded booking as 'pending' — indistinguishable from one
     * that never paid. A booking whose money has been sent back is 'refunded'.
     */
    private function syncBookingPaymentState(int $bookingId): void
    {
        if ($bookingId <= 0) {
            return;
        }

        $totals = $this->paymentRepository->getBookingPaymentTotals($bookingId);
        $this->bookingRepository->updateAmountPaid($bookingId, max(0.0, $totals['net']));

        // 'reversed' covers a payment an operator marked refunded by hand, which
        // writes no refund row — without it such a booking reported 'pending',
        // the same as one that never paid at all.
        $wasReversed = $totals['refunded'] > 0 || ($totals['reversed'] ?? 0) > 0;

        if ($wasReversed && $totals['net'] <= 0.009) {
            $before = $this->bookingRepository->find($bookingId);
            $this->bookingRepository->update($bookingId, ['payment_status' => 'refunded']);
            if ($before && (string) ($before->payment_status ?? '') !== 'refunded') {
                /**
                 * A booking's money has all been sent back (its payment status just became
                 * 'refunded'). The booking's own status is not changed by a refund.
                 *
                 * @since 3.3.0
                 * @param int $bookingId
                 */
                do_action('yatra_booking_payment_refunded', $bookingId);
            }
        }
    }

    /**
     * Format payment for API response
     * 
     * @param object $payment Raw payment data
     * @return array
     */
    /**
     * Format a raw payment row for the REST API.
     *
     * `public` so other services (notably {@see \Yatra\Services\CustomerService::getPaymentsForBookingIds()})
     * can share the same formatter and we don't end up with two competing
     * shapes — that's how the Account → Payments tab used to render
     * blank/N/A for `date`, `method`, `reference`, and `type` even after the
     * formatter here was updated.
     */
    public function formatPayment(object $payment): array
    {
        $contactName = isset($payment->contact_first_name)
            ? trim($payment->contact_first_name . ' ' . ($payment->contact_last_name ?? ''))
            : null;

        $status = (string) ($payment->status ?? 'pending');
        $gateway = (string) ($payment->gateway ?? '');
        $bookingRef = $payment->booking_reference ?? null;
        $processedAt = $payment->processed_at ?? null;
        $createdAt = $payment->created_at ?? null;
        $paymentDate = ($processedAt !== null && $processedAt !== '') ? $processedAt : ($createdAt ?? '');

        // Build a human-readable payment reference once, then expose it under
        // both `payment_number` (canonical) and `reference` (what the React
        // Payment type at resources/js/pages/account/types.ts expects).
        $reference = sprintf('PAY-%06d', (int) $payment->id);

        return [
            'id' => (int) $payment->id,
            'booking_id' => (int) $payment->booking_id,
            'booking_reference' => $bookingRef,
            'booking_number' => ($bookingRef !== null && $bookingRef !== '')
                ? (string) $bookingRef
                : '#' . (int) ($payment->booking_id ?? 0),
            'contact_email' => $payment->contact_email ?? null,
            'contact_name' => $contactName,
            'customer_name' => $contactName,
            'customer_email' => $payment->contact_email ?? null,
            // The booking's customer record, so the admin screens can link to it.
            'customer_id' => ((int) ($payment->customer_id ?? 0) ?: (int) ($payment->booking_customer_id ?? 0)) ?: null,
            'trip_title' => $payment->trip_title ?? null,
            'transaction_id' => $payment->transaction_id,
            'gateway' => $payment->gateway,
            'payment_method' => $gateway,
            // Display label resolved from the gateway registry. `payment_method`
            // stays the raw stored value because the list filter posts it back as
            // `gateway`; this is purely what the UI should print. Without it the
            // list mixed registry slugs ("paypal") with whatever a manually added
            // payment happened to store ("PayPal", "Credit Card").
            'payment_method_label' => self::gatewayLabel($gateway),
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_status' => $status,
            'payment_type' => $payment->payment_type,
            'notes' => $payment->notes,
            'processed_at' => $payment->processed_at,
            'created_at' => $payment->created_at,
            'payment_date' => $paymentDate,
            'payment_number' => $reference,
            // Aliases for the React Payment interface (account page).
            // Without these, the payments tab rendered:
            //  - reference: undefined  → blank line above "Booking:" label
            //  - method: undefined     → blank under "Payment Method"
            //  - date: undefined       → formatDate(undefined) → "N/A"
            //  - type: undefined       → paymentTypeLabel(undefined) → empty
            // Keeping the existing payment_* fields preserves any other
            // consumer that reads them.
            'reference' => $reference,
            'method' => $gateway,
            'method_label' => self::gatewayLabel($gateway),
            'date' => $paymentDate,
            'type' => $payment->payment_type,
        ];
    }

    /**
     * Choices for the Payments screen's method filter.
     *
     * The gateways enabled now plus every method that already has payments, so a
     * switched-off gateway stays filterable for its history and nothing is offered
     * that can only ever return an empty list. Labels are the same ones the table
     * prints; spellings of one method ("bank_transfer", "Bank Transfer") are offered once.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getPaymentMethodOptions(): array
    {
        $values = [];
        if (class_exists(\Yatra\PaymentGateways\PaymentGatewayRegistry::class)) {
            try {
                foreach (\Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance()->getEnabledGateways() as $id => $enabled) {
                    // "Pay later" reserves the booking without recording a payment,
                    // so it has nothing to filter unless history says otherwise.
                    $supports = method_exists($enabled, 'getSupports') ? (array) $enabled->getSupports() : [];
                    if (!in_array('pay_later', $supports, true)) {
                        $values[] = (string) $id;
                    }
                }
            } catch (\Throwable $e) {
                // Registry unavailable — history alone still gives a usable list.
            }
        }
        $values = array_merge($values, $this->paymentRepository->getDistinctGateways());

        $options = [];
        foreach ($values as $value) {
            $label = self::gatewayLabel($value);
            $key = self::gatewayKey($value);
            if ($label === '' || isset($options[$key])) {
                continue;
            }
            $options[$key] = ['value' => $value, 'label' => $label];
        }

        uasort($options, static function (array $a, array $b): int {
            return strcasecmp($a['label'], $b['label']);
        });

        return array_values($options);
    }

    /**
     * One key per method, whatever the spelling: checkout stores gateway ids
     * ("bank_transfer") while the Add Payment form stores English names
     * ("Bank Transfer"). Deliberately not the translated label, so grouping is the
     * same in every language and with Yatra Pro active or not.
     */
    private static function gatewayKey(string $gateway): string
    {
        $key = strtolower(trim($gateway));

        return trim((string) preg_replace('/[\s.\-]+/', '_', $key), '_');
    }

    /**
     * Human label for a stored gateway value.
     *
     * Resolves through the gateway registry first so the wording matches what the
     * customer saw at checkout (and what the payment emails print — see
     * BookingEmailRichMergeTags::gatewayLabel). Values recorded by hand may already
     * be human ("Credit Card"), so anything unregistered is title-cased rather than
     * discarded.
     *
     * @param string $gateway
     * @return string
     */
    private static function gatewayLabel(string $gateway): string
    {
        $gateway = trim($gateway);
        if ($gateway === '') {
            return '';
        }

        if (class_exists(\Yatra\PaymentGateways\PaymentGatewayRegistry::class)) {
            try {
                // The operator's own Gateway Title when they set one, as at checkout.
                $title = trim(\Yatra\PaymentGateways\PaymentGatewayRegistry::getInstance()->resolveGatewayTitle(self::gatewayKey($gateway)));
                if ($title !== '') {
                    return $title;
                }
            } catch (\Throwable $e) {
                // Registry unavailable (e.g. called before gateways register) —
                // fall through to the humanized form rather than failing the list.
            }
        }

        return ucwords(str_replace(['_', '-'], ' ', $gateway));
    }
}

