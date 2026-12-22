<?php

namespace Leaf\Billing\Paddle;

/**
 * A Paddle transaction, shaped for Leaf Billing's Session class
 */
class Transaction
{
    /** Statuses that mean the money was captured */
    public const PAID_STATUSES = ['paid', 'completed'];

    /** The transaction id, txn_... */
    public $id;

    /** The page that opens Paddle Checkout for this transaction */
    public $url;

    /** open, completed or expired, as Leaf Billing's Session reads it */
    public $status;

    /** paid or unpaid */
    public $payment_status;

    /** The status exactly as Paddle sent it */
    public $paddle_status;

    /** Grand total in the currency's lowest denomination, once Paddle has worked it out */
    public $amount;

    public $currency;
    public $metadata;

    /**
     * The subscription this transaction belongs to. Paddle creates the
     * subscription a moment after payment, so a subscription checkout
     * carries its own id here until then.
     */
    public $subscription;

    /** The Paddle customer id, ctm_... */
    public $customer;

    public $expires_at;
    public $payment_method_types;
    public $success_url;
    public $cancel_url;

    /** The transaction exactly as Paddle sent it */
    public $data;

    public function __construct(array $transaction)
    {
        $status = (string) ($transaction['status'] ?? '');
        $customData = is_array($transaction['custom_data'] ?? null) ? $transaction['custom_data'] : [];
        $total = $transaction['details']['totals']['grand_total'] ?? null;

        $this->id = (string) ($transaction['id'] ?? '');
        $this->url = (string) ($transaction['checkout']['url'] ?? '');
        $this->paddle_status = $status;
        $this->payment_status = in_array($status, static::PAID_STATUSES, true) ? 'paid' : 'unpaid';
        $this->status = $this->payment_status === 'paid'
            ? 'completed'
            : ($status === 'canceled' ? 'expired' : 'open');
        $this->amount = $total === null ? null : (int) $total;
        $this->currency = $transaction['currency_code'] ?? null;
        $this->metadata = $customData;
        $this->subscription = $transaction['subscription_id']
            ?? (isset($customData['tier_id']) ? $this->id : null);
        $this->customer = $transaction['customer_id'] ?? null;
        $this->expires_at = null;
        $this->payment_method_types = [];
        $this->success_url = null;
        $this->cancel_url = null;
        $this->data = $transaction;
    }

    /**
     * Did the customer pay exactly what you asked for?
     *
     * @param int $amount The total you expected, in the lowest denomination
     * @param string $currency The currency you expected
     */
    public function paid(int $amount, string $currency): bool
    {
        return $this->payment_status === 'paid'
            && $this->amount === $amount
            && strtoupper((string) $this->currency) === strtoupper($currency);
    }

    public function toArray(): array
    {
        return $this->data;
    }
}
