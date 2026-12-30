# Leaf Billing: Paddle

Sell subscriptions and one-time products from a Leaf app with [Paddle](https://paddle.com). Paddle is the merchant of record, so it collects and remits sales tax for you. You use the same `billing()` calls as with Stripe and Paystack.

```bash
leaf install paddle
```

Or with Composer:

```bash
composer require leafs/paddle
```

## Setup

You need three values from your Paddle dashboard, under **Developer tools**:

- an API key, from **Authentication**
- a client-side token, from the same page
- the secret key of a notification destination that points at `/billing/webhook`, from **Notifications**

```env
BILLING_PROVIDER=paddle
PADDLE_API_KEY=pdl_sdbx_apikey_...
PADDLE_CLIENT_TOKEN=test_...
PADDLE_WEBHOOK_SECRET=pdl_ntfset_...
```

Add the connection to `config/billing.php`:

```php
'connections' => [
    'paddle' => [
        'driver' => 'paddle',
        'secrets.apiKey' => _env('PADDLE_API_KEY'),
        'secrets.clientToken' => _env('PADDLE_CLIENT_TOKEN'),
        'secrets.webhook' => _env('PADDLE_WEBHOOK_SECRET'),
        'currency' => [
            'name' => 'usd',
            'symbol' => '$',
            'locale' => 'en_US',
        ],
    ],
],
```

Sandbox and live are separate Paddle accounts with separate keys. A key that starts with `pdl_sdbx_` talks to the sandbox, and any other key talks to live. Set `'sandbox' => true` on the connection if you ever need to force it.

## The checkout page

Paddle Checkout opens inside a page on your own site. When you create a payment, Paddle gives back a link to that page with `?_ptxn=` and the transaction id added, and Paddle.js opens the checkout when it sees it.

The driver uses `/billing/checkout` for that page. Set the same address as your **default payment link** in Paddle, under **Checkout settings**, and add your domain under **Website approval**. Paddle refuses to create transactions until a default payment link is set.

A minimal page:

```blade
@php($paddle = billing()->clientSettings())

<script src="https://cdn.paddle.com/paddle/v2/paddle.js"></script>
<script>
    const transaction = new URLSearchParams(location.search).get('_ptxn');

    if ('{{ $paddle['environment'] }}' === 'sandbox') {
        Paddle.Environment.set('sandbox');
    }

    Paddle.Initialize({
        token: '{{ $paddle['token'] }}',
        checkout: {
            settings: {
                successUrl: location.origin + '/billing/callback?txn=' + transaction,
            },
        },
    });
</script>
```

## Subscriptions

Define tiers in `config/billing.php` as usual, then create them in Paddle once:

```php
billing()->initialize();
```

That makes one Paddle product per tier and one price per billing period, and keeps their ids in `storage/billing/paddle.json`. A tier's `trialDays` becomes the price's trial period. Run it again after you add a tier. Products and prices that already exist are left alone.

```php
$session = billing()->subscribe(['id' => $priceId]);

return response()->redirect($session->url());
```

After checkout the customer lands on `/billing/callback`:

```php
$session = billing()->callback();

if ($session && $session->isSuccessful()) {
    $session->activateSubscription();
}
```

The transaction is read from Paddle with your API key, so only a transaction on your own account is ever returned.

### Managing a subscription

```php
// move to another tier now. Paddle bills or credits the difference,
// or bills nothing yet if the customer is still on a trial.
billing()->changeSubscription(['id' => $newPriceId]);

// cancel when the paid period ends
billing()->cancelSubscription($subscriptionId);

// cancel right now
billing()->cancelSubscription($subscriptionId, false);

// undo a cancellation that has not taken effect yet
billing()->resumeSubscription($subscriptionId);

// Paddle's hosted page for invoices, payment methods and cancelling
return response()->redirect(billing()->portal());
```

A portal link works for one visit and then expires, so ask for a new one every time.

## Webhooks

```php
$event = billing()->webhook();

if ($event->is('subscription.activated')) {
    $event->activateSubscription();
}

if ($event->is('transaction.completed')) {
    if (($event->data()['object']['origin'] ?? null) === 'subscription_recurring') {
        $event->renewSubscription();
    }
}

if ($event->is('subscription.past_due')) {
    $event->markSubscriptionPastDue();
}

if ($event->is('subscription.canceled')) {
    $event->cancelSubscription();
}
```

`billing()->webhook()` refuses a request with a wrong signature or a timestamp more than 30 seconds off, and answers `401`. Paddle signs again on every retry, so a delivery that was refused by mistake comes back. Change the window with `'webhook.tolerance'` on the connection.

Three things to keep in mind when you write the handler:

- Paddle waits 5 seconds for a `2xx`. Anything else is retried, up to 60 times over 3 days on live. Answer quickly and do slow work afterwards.
- A retry carries the same `$event->id()`, so it is safe to dedupe on.
- Events can arrive out of order. Write handlers that set the latest state, not ones that depend on the order.

Paddle creates a subscription a moment after the first payment. When `subscription.created` arrives, the driver ties the new subscription id to the row that was made at checkout.

## One-time payments

`amount` is in the currency's lowest denomination, so `1000` is $10.00.

```php
$session = billing()->charge([
    'amount' => 1000,
    'name' => 'Lifetime access',
    'metadata' => ['order' => 'order_123'],
]);

return response()->redirect($session->url());
```

To charge for prices from your Paddle catalog, pass `items`:

```php
$session = billing()->charge([
    'items' => [['price_id' => 'pri_01h...', 'quantity' => 1]],
]);
```

Paddle adds tax at checkout, so check the total after payment with the amount you expect to have been charged:

```php
$transaction = billing()->callback()->session();

if ($transaction->paid(1200, 'USD')) {
    // paid in full
}
```

## Using the API directly

```php
$paddle = billing()->provider();

$transaction = $paddle->get('/transactions/txn_01h...');
$subscriptions = $paddle->get('/subscriptions', ['customer_id' => 'ctm_01h...']);
```
