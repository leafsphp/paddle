<?php

namespace Leaf\Billing;

use Leaf\Billing\Paddle\Exception as PaddleException;
use Leaf\Billing\Paddle\Provider;
use Leaf\Billing\Paddle\Transaction;

/**
 * Leaf Billing Paddle
 * -----------
 * Paddle provider for Leaf Billing. Paddle is the merchant of record, so
 * it collects and remits sales tax for you.
 */
class Paddle implements BillingProvider
{
    /**
     * How far a signed timestamp may be from the server's clock, in seconds.
     * Paddle signs again on every retry, so a refused delivery comes back.
     */
    public const WEBHOOK_TOLERANCE = 30;

    /**
     * Billing periods and the Paddle interval each one maps to
     */
    public const INTERVALS = [
        'daily' => 'day',
        'weekly' => 'week',
        'monthly' => 'month',
        'yearly' => 'year',
    ];

    /**
     * Currencies Paddle counts in whole units
     */
    public const ZERO_DECIMAL = ['JPY', 'KRW'];

    /**
     * Config for billing
     */
    protected $config = [];

    /**
     * Paddle API client
     */
    protected Provider $provider;

    /**
     * Paddle prices, keyed by price id
     */
    protected $tiers = [];

    /**
     * Paddle products, keyed by tier name
     */
    protected $products = [];

    /**
     * Errors caught during operations
     */
    protected array $errors = [];

    public function __construct($billingSettings = [])
    {
        $this->config = $billingSettings;
        $this->provider = new Provider($billingSettings['connection'] ?? []);

        $this->loadCatalog();
    }

    /**
     * @inheritDoc
     *
     * Creates one Paddle product per tier and one price per billing period,
     * then keeps their ids in storage. Run it again after you add a tier:
     * products and prices that already exist are left alone.
     */
    public function initialize(): bool
    {
        $this->loadCatalog();

        try {
            foreach (static::tierPrices($this->config['tiers'] ?? [], $this->currency()) as $key => $tier) {
                if ($this->findTier(['name' => $tier['name'], 'period' => $tier['billingPeriod']])) {
                    continue;
                }

                if (!isset($this->products[$tier['name']])) {
                    $product = $this->provider->post('/products', array_filter([
                        'name' => $tier['name'],
                        'description' => $tier['description'] ?? null,
                        'tax_category' => $this->config['connection']['taxCategory'] ?? 'standard',
                    ]));

                    $this->products[$tier['name']] = $product['id'];
                }

                $price = $this->provider->post('/prices', static::pricePayload($tier, $this->products[$tier['name']]));

                $this->tiers[$price['id']] = (new Tier($price['id'], $tier))->toArray();
            }
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        return (bool) storage()->createFile(StoragePath('billing/paddle.json'), json_encode([
            'sandbox' => $this->provider->isSandbox(),
            'products' => $this->products,
            'tiers' => $this->tiers,
        ]), ['recursive' => true]);
    }

    /**
     * @inheritDoc
     */
    public function customer(): ?Customer
    {
        $customerId = auth()->user()->billing_id ?? null;

        if (!$customerId) {
            return null;
        }

        try {
            return new Customer(new Paddle\Customer(
                $this->provider->get('/customers/' . rawurlencode($customerId))
            ));
        } catch (\Throwable $th) {
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function updateCustomer(string $customerId): void
    {
        if ($customerId === '' || auth()->user()->billing_id === $customerId) {
            return;
        }

        db()
            ->update(\Leaf\Auth\Config::get('db.table'))
            ->params(['billing_id' => $customerId])
            ->where(\Leaf\Auth\Config::get('id.key'), auth()->user()->id)
            ->execute();
    }

    /**
     * @inheritDoc
     */
    public function createCustomer(?array $data = null): bool
    {
        if (auth()->user()->billing_id ?? null) {
            return true;
        }

        $user = auth()->user();
        $email = $data['email'] ?? $user->email ?? null;

        try {
            $customer = $this->provider->post('/customers', array_filter([
                'email' => $email,
                'name' => $data['name'] ?? $user->name ?? null,
                'custom_data' => ['user_id' => (string) $user->id],
            ]));
        } catch (PaddleException $exception) {
            // Paddle keeps one customer per email, so an email it has seen
            // before is looked up instead
            if ($exception->status() !== 409) {
                $this->errors[] = $exception->getMessage();

                return false;
            }

            try {
                $customer = $this->provider->get('/customers', ['email' => $email])[0] ?? null;
            } catch (\Throwable $th) {
                $customer = null;
            }

            if (!$customer) {
                $this->errors[] = $exception->getMessage();

                return false;
            }
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        $this->updateCustomer($customer['id']);

        return true;
    }

    /**
     * @inheritDoc
     *
     * `amount` is in the currency's lowest denomination, so 1000 is $10.00.
     * Pass `items` instead to charge for prices from your Paddle catalog.
     */
    public function charge(array $data): Session
    {
        $currency = strtoupper($data['currency'] ?? $this->currency());

        $items = $data['items'] ?? [[
            'quantity' => 1,
            'price' => [
                'description' => $data['description'] ?? ($data['name'] ?? 'One-time payment'),
                'name' => $data['name'] ?? null,
                'unit_price' => [
                    'amount' => (string) (int) $data['amount'],
                    'currency_code' => $currency,
                ],
                'product' => [
                    'name' => $data['name'] ?? 'One-time payment',
                    'tax_category' => $this->config['connection']['taxCategory'] ?? 'standard',
                ],
            ],
        ]];

        return new Session(new Transaction(
            $this->provider->post('/transactions', array_merge(array_filter([
                'items' => $items,
                'customer_id' => $data['customer'] ?? $this->customerId(),
                // prices from the catalog already carry their currency
                'currency_code' => isset($data['items']) ? null : $currency,
                'custom_data' => $this->customData($data['metadata'] ?? []),
                'checkout' => ['url' => $data['url'] ?? $this->checkoutUrl()],
            ]), $data['_paddle'] ?? []))
        ));
    }

    /**
     * @inheritDoc
     */
    public function subscribe(array $data): Session
    {
        $user = auth()->user();
        $tier = $this->findTier($data);

        if (!$tier) {
            throw new \Exception('Paddle tier not found. Run initialize() after adding tiers to your billing config.');
        }

        $session = $this->charge([
            'items' => [['price_id' => $tier['id'], 'quantity' => 1]],
            'metadata' => array_merge([
                'tier' => $tier['name'],
                'tier_id' => $tier['id'],
            ], $data['metadata'] ?? []),
            'url' => $data['urls']['checkout'] ?? null,
        ]);

        // a returning customer whose old subscription is cancelled gets a
        // fresh row. Only an in-flight or live subscription reuses its row.
        $current = $user->subscriptions()
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->first();

        $trialDays = (int) ($tier['trialDays'] ?? 0);

        $row = [
            'name' => $tier['name'],
            'plan_id' => $tier['id'],
            'payment_session_id' => $session->id,
            'status' => Subscription::STATUS_INCOMPLETE,
            'start_date' => tick()->format('YYYY-MM-DD HH:mm:ss'),
            'end_date' => tick()->add(1, rtrim($tier['billingPeriod'], 'ly'))->format('YYYY-MM-DD HH:mm:ss'),
            'trial_ends_at' => $trialDays ? tick()->add($trialDays, 'days')->format('YYYY-MM-DD HH:mm:ss') : null,
        ];

        if ($current && $current['status'] === Subscription::STATUS_INCOMPLETE) {
            db()->update('subscriptions')->params($row)->where('id', $current['id'])->execute();
        } elseif (!$current) {
            $originalTimeStampsConfig = \Leaf\Auth\Config::get('timestamps');

            \Leaf\Auth\Config::set(['timestamps' => false]);

            $user->subscriptions()->create($row);

            \Leaf\Auth\Config::set(['timestamps' => $originalTimeStampsConfig]);
        }

        return $session;
    }

    /**
     * @inheritDoc
     *
     * The customer is moved straight away and Paddle bills or credits the
     * difference. Pass `proration` to pick another of Paddle's proration
     * modes, for example `prorated_next_billing_period`. A trial is always
     * moved without billing, since that is the only mode Paddle allows.
     */
    public function changeSubscription(array $data): bool
    {
        $user = auth()->user();
        $tier = $this->findTier($data);
        $subscriptionId = $user->subscription()['subscription_id'] ?? null;

        if (!$tier || !$subscriptionId) {
            $this->errors[] = 'No tier or active subscription to change.';

            return false;
        }

        try {
            $path = '/subscriptions/' . rawurlencode($subscriptionId);

            // asked from Paddle, since the saved status can lag behind a
            // trial that just ended and the upgrade would go unbilled
            $onTrial = ($this->provider->get($path)['status'] ?? null) === 'trialing';

            $this->provider->patch($path, [
                'items' => [['price_id' => $tier['id'], 'quantity' => 1]],
                'proration_billing_mode' => $onTrial ? 'do_not_bill' : ($data['proration'] ?? 'prorated_immediately'),
            ]);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        db()
            ->update('subscriptions')
            ->params([
                'name' => $tier['name'],
                'plan_id' => $tier['id'],
            ])
            ->where('subscription_id', $subscriptionId)
            ->execute();

        return true;
    }

    /**
     * @inheritDoc
     */
    public function cancelSubscription(string $id, bool $atPeriodEnd = true): bool
    {
        try {
            $this->provider->post('/subscriptions/' . rawurlencode($id) . '/cancel', [
                'effective_from' => $atPeriodEnd ? 'next_billing_period' : 'immediately',
            ]);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     *
     * Removes a cancellation that was scheduled for the end of the period.
     * A subscription that has already ended cannot be resumed.
     */
    public function resumeSubscription(string $id): bool
    {
        try {
            $this->provider->patch('/subscriptions/' . rawurlencode($id), [
                'scheduled_change' => null,
            ]);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     *
     * The link is for one visit and expires, so ask for a new one each
     * time. Paddle's portal has no return address, so $returnUrl is unused.
     */
    public function portal(?string $returnUrl = null): ?string
    {
        $customerId = auth()->user()->billing_id ?? null;

        if (!$customerId) {
            return null;
        }

        $subscriptionId = auth()->user()->subscription()['subscription_id'] ?? null;

        try {
            $session = $this->provider->post(
                '/customers/' . rawurlencode($customerId) . '/portal-sessions',
                static::isSubscriptionId($subscriptionId) ? ['subscription_ids' => [$subscriptionId]] : []
            );
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return null;
        }

        return $session['urls']['general']['overview'] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function session(string $id): ?Session
    {
        try {
            return new Session(new Transaction(
                $this->provider->get('/transactions/' . rawurlencode($id))
            ));
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function webhook(): Event
    {
        $payload = (string) @file_get_contents('php://input');
        $connection = $this->config['connection'] ?? [];

        if (!static::verifyWebhook($payload, $_SERVER['HTTP_PADDLE_SIGNATURE'] ?? null, $connection)) {
            // any answer outside 2xx makes Paddle try again later
            return response()->exit('Invalid signature', 401);
        }

        // read the event from the bytes that were just verified
        $event = json_decode($payload, true);

        if (!is_array($event) || !isset($event['event_type'])) {
            return response()->exit('Invalid payload', 400);
        }

        $normalized = static::normalizeEvent($event);
        $object = $normalized['data']['object'];

        // Paddle creates the subscription after the first payment, so this
        // is the first time its id is known. Tie it to the row that was
        // made at checkout.
        if (strpos($normalized['type'], 'subscription.') === 0 && !empty($object['transaction_id'])) {
            db()
                ->update('subscriptions')
                ->params(['subscription_id' => $object['id']])
                ->where('payment_session_id', $object['transaction_id'])
                ->execute();
        }

        return new Event($normalized);
    }

    /**
     * @inheritDoc
     *
     * The transaction is read from Paddle with your key, so only a
     * transaction on your own account is ever returned.
     */
    public function callback(): ?Session
    {
        $transactionId = request()->get('_ptxn')
            ?? request()->get('txn')
            ?? request()->get('transaction_id');

        if (!is_string($transactionId) || !preg_match('/^txn_[a-z0-9]+$/', $transactionId)) {
            return null;
        }

        return $this->session($transactionId);
    }

    /**
     * @inheritDoc
     */
    public function tiers(?string $billingPeriod = null): array
    {
        if (!$billingPeriod) {
            return $this->tiers;
        }

        return array_filter($this->tiers, function ($tier) use ($billingPeriod) {
            return $tier['billingPeriod'] === $billingPeriod;
        });
    }

    /**
     * @inheritDoc
     */
    public function tier(string $id): ?array
    {
        return $this->tiers[$id] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function periods(): array
    {
        return array_values(array_unique(array_column($this->tiers, 'billingPeriod')));
    }

    /**
     * @inheritDoc
     */
    public function providerName(): string
    {
        return 'paddle';
    }

    /**
     * @inheritDoc
     */
    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * @inheritDoc
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * What the checkout page needs to open Paddle.js
     *
     * @return array{token: ?string, environment: string}
     */
    public function clientSettings(): array
    {
        return [
            'token' => $this->config['connection']['secrets.clientToken'] ?? null,
            'environment' => $this->provider->isSandbox() ? 'sandbox' : 'production',
        ];
    }

    /**
     * Check that a webhook was sent by Paddle.
     *
     * Paddle sends `Paddle-Signature: ts=<time>;h1=<signature>`, where the
     * signature is hex(HMAC_SHA256(secret, time + ":" + body)) made with
     * the notification destination's secret key. A request with no usable
     * header, an old timestamp, or a connection with no secret set is
     * never accepted.
     *
     * @param string $payload The raw request body, before any parsing
     * @param string|null $header The `Paddle-Signature` header
     * @param array $connection The paddle connection from the billing config
     * @param int|null $now The current time, for tests
     */
    public static function verifyWebhook(string $payload, ?string $header, array $connection, ?int $now = null): bool
    {
        $secret = $connection['secrets.webhook'] ?? null;

        if (!is_string($secret) || $secret === '' || !is_string($header) || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(';', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 'ts') {
                if ($timestamp !== null || !preg_match('/^[0-9]{1,12}$/', $pair[1])) {
                    return false;
                }

                $timestamp = $pair[1];
            }

            // more than one h1 is sent while a secret is being rotated
            if ($pair[0] === 'h1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || !$signatures) {
            return false;
        }

        $tolerance = (int) ($connection['webhook.tolerance'] ?? static::WEBHOOK_TOLERANCE);

        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . ':' . $payload, $secret);

        foreach ($signatures as $signature) {
            if (preg_match('/^[0-9a-f]{64}$/', $signature) && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turn a Paddle notification into the shape Leaf Billing's Event reads.
     *
     * The entity becomes `data.object`. Its `custom_data` is also given as
     * `metadata` and its `customer_id` as `customer`, so the Event helpers
     * (user, subscription, tier, metadata, ...) work as they do for other
     * providers.
     *
     * @param array $payload The decoded webhook body
     */
    public static function normalizeEvent(array $payload): array
    {
        $type = (string) $payload['event_type'];
        $object = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $object['metadata'] = is_array($object['custom_data'] ?? null) ? $object['custom_data'] : [];
        $object['customer'] = $object['customer_id'] ?? null;

        if (strpos($type, 'transaction.') === 0 && !empty($object['subscription_id'])) {
            // lets Event::subscription() find the row from a payment event
            $object['subscription_code'] = $object['subscription_id'];
        }

        if (strpos($type, 'subscription.') === 0 && isset($object['items'][0]['price']['id'])) {
            // where Event::tier() looks for the plan a subscription is on
            $object['items']['data'] = [['plan' => ['id' => $object['items'][0]['price']['id']]]];
        }

        return [
            'type' => $type,
            'data' => ['object' => $object],
            // the same on every retry, so it is safe to dedupe on
            'id' => $payload['event_id'] ?? null,
            'created' => isset($payload['occurred_at']) ? (strtotime((string) $payload['occurred_at']) ?: null) : null,
            'notification' => $payload['notification_id'] ?? null,
        ];
    }

    /**
     * Expand config tiers into one entry per price
     *
     * @param array $tiers The `tiers` list from the billing config
     * @param string $currency The currency prices are charged in
     */
    public static function tierPrices(array $tiers, string $currency = 'USD'): array
    {
        $prices = [];
        $currency = strtoupper($currency);

        foreach ($tiers as $tier) {
            $name = (string) ($tier['name'] ?? '');

            if ($tier['price'] ?? null) {
                $prices["$name:one-time"] = array_merge($tier, [
                    'billingPeriod' => 'one-time',
                    'currency' => strtolower($currency),
                    'amount' => static::minorUnits($tier['price'], $currency),
                ]);

                continue;
            }

            foreach (array_keys(static::INTERVALS) as $period) {
                if (!($tier["price.$period"] ?? null)) {
                    continue;
                }

                $prices["$name:$period"] = array_merge($tier, [
                    'type' => $period,
                    'billingPeriod' => $period,
                    'currency' => strtolower($currency),
                    'price' => $tier["price.$period"],
                    'amount' => static::minorUnits($tier["price.$period"], $currency),
                ]);
            }
        }

        return $prices;
    }

    /**
     * The body that creates a Paddle price for a tier
     *
     * @param array $tier One entry from tierPrices()
     * @param string $productId The Paddle product the price belongs to
     */
    public static function pricePayload(array $tier, string $productId): array
    {
        $period = $tier['billingPeriod'];
        $recurring = isset(static::INTERVALS[$period]);

        $payload = [
            'product_id' => $productId,
            // for your team. Customers see `name`.
            'description' => $tier['name'] . ($recurring ? ' (' . ucfirst($period) . ')' : ''),
            'name' => $recurring ? ucfirst($period) : $tier['name'],
            'unit_price' => [
                'amount' => (string) $tier['amount'],
                'currency_code' => strtoupper($tier['currency']),
            ],
            // one plan per customer
            'quantity' => ['minimum' => 1, 'maximum' => 1],
        ];

        if ($recurring) {
            $payload['billing_cycle'] = ['interval' => static::INTERVALS[$period], 'frequency' => 1];

            if ((int) ($tier['trialDays'] ?? 0) > 0) {
                $payload['trial_period'] = ['interval' => 'day', 'frequency' => (int) $tier['trialDays']];
            }
        }

        return $payload;
    }

    /**
     * Turn a price into the currency's lowest denomination.
     * 19.99 * 100 is 1998.9999... as a float, so the result is rounded.
     */
    public static function minorUnits($price, string $currency = 'USD'): int
    {
        $factor = in_array(strtoupper($currency), static::ZERO_DECIMAL, true) ? 1 : 100;

        return (int) round(((float) $price) * $factor);
    }

    protected static function isSubscriptionId($id): bool
    {
        return is_string($id) && strpos($id, 'sub_') === 0;
    }

    protected function loadCatalog(): void
    {
        $path = StoragePath('billing/paddle.json');

        if (!storage()->exists($path)) {
            return;
        }

        $catalog = json_decode((string) storage()->read($path), true);

        // sandbox and live have separate catalogs, so ids saved for one
        // are never used with the other
        if (!is_array($catalog) || ($catalog['sandbox'] ?? null) !== $this->provider->isSandbox()) {
            return;
        }

        $this->products = $catalog['products'] ?? [];
        $this->tiers = $catalog['tiers'] ?? [];
    }

    protected function findTier(array $data): ?array
    {
        if ($data['id'] ?? null) {
            return $this->tier($data['id']);
        }

        foreach ($this->tiers as $tier) {
            if ($tier['name'] !== ($data['name'] ?? null)) {
                continue;
            }

            if (!isset($data['period']) || $tier['billingPeriod'] === $data['period']) {
                return $tier;
            }
        }

        return null;
    }

    protected function currency(): string
    {
        return strtoupper((string) ($this->config['connection']['currency']['name'] ?? 'USD'));
    }

    /**
     * The page in your app that loads Paddle.js. Paddle adds `?_ptxn=` and
     * the transaction id to it, and Paddle.js opens the checkout.
     */
    protected function checkoutUrl(): string
    {
        return request()->getUrl() . ($this->config['urls']['checkout'] ?? '/billing/checkout');
    }

    /**
     * The signed-in user's Paddle customer id, made on first use
     */
    protected function customerId(): ?string
    {
        if (!function_exists('auth') || !auth()->user()) {
            return null;
        }

        if (!(auth()->user()->billing_id ?? null)) {
            $this->createCustomer();
        }

        return db()
            ->select(\Leaf\Auth\Config::get('db.table'), 'billing_id')
            ->where(\Leaf\Auth\Config::get('id.key'), auth()->user()->id)
            ->first()['billing_id'] ?? null;
    }

    protected function customData(array $metadata): array
    {
        if (function_exists('auth') && auth()->user() && !isset($metadata['user_id'])) {
            $metadata['user_id'] = (string) auth()->user()->id;
        }

        return $metadata;
    }
}
