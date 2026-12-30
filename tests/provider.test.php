<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Leaf\Billing\Paddle;
use Leaf\Billing\Paddle\Exception;
use Leaf\Billing\Paddle\Provider;
use Leaf\Billing\Paddle\Transaction;

/**
 * A provider whose requests are answered from a queue and recorded
 */
function paddleProvider(array $responses, array &$history, array $config = ['secrets.apiKey' => 'pdl_sdbx_apikey_test']): Provider
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Provider(array_merge($config, [
        'client' => new Client(['handler' => $stack, 'base_uri' => Provider::SANDBOX_URL]),
    ]));
}

function paddleJson(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

/**
 * A driver with two tiers, whose signed-in user is subscribed to Starter
 */
function paddleSubscriber(array $responses, array &$history): Paddle
{
    if (!function_exists('StoragePath')) {
        function StoragePath($path = '')
        {
            return sys_get_temp_dir() . '/leaf-paddle-tests/' . $path;
        }
    }

    if (!function_exists('db')) {
        function db()
        {
            static $db = null;

            return $db ??= new \Leaf\Db();
        }
    }

    if (!function_exists('auth')) {
        function auth()
        {
            return new class () {
                public function user()
                {
                    return new class () {
                        public function subscription()
                        {
                            return db()->select('subscriptions')->first();
                        }
                    };
                }
            };
        }
    }

    $catalog = StoragePath('billing/paddle.json');

    if (!is_dir(dirname($catalog))) {
        mkdir(dirname($catalog), 0777, true);
    }

    file_put_contents($catalog, json_encode([
        'sandbox' => true,
        'products' => [],
        'tiers' => [
            'pri_starter' => ['id' => 'pri_starter', 'name' => 'Starter', 'billingPeriod' => 'monthly'],
            'pri_pro' => ['id' => 'pri_pro', 'name' => 'Pro', 'billingPeriod' => 'monthly'],
        ],
    ]));

    db()->connect(['dbtype' => 'sqlite', 'dbname' => ':memory:']);
    db()->query('CREATE TABLE IF NOT EXISTS subscriptions (id INTEGER PRIMARY KEY, name TEXT, plan_id TEXT, subscription_id TEXT)')->execute();
    db()->delete('subscriptions')->execute();
    db()->insert('subscriptions')->params(['name' => 'Starter', 'plan_id' => 'pri_starter', 'subscription_id' => 'sub_01'])->execute();

    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Paddle(['connection' => [
        'secrets.apiKey' => 'pdl_sdbx_apikey_test',
        'client' => new Client(['handler' => $stack, 'base_uri' => Provider::SANDBOX_URL]),
    ]]);
}

describe('talking to Paddle', function () {
    test('requests carry the key and the API version', function () {
        $history = [];
        $provider = paddleProvider([paddleJson(201, ['data' => ['id' => 'txn_01']])], $history);

        $transaction = $provider->post('/transactions', ['items' => [['price_id' => 'pri_01', 'quantity' => 1]]]);
        $request = $history[0]['request'];

        expect($transaction)->toBe(['id' => 'txn_01']);
        expect($request->getMethod())->toBe('POST');
        expect((string) $request->getUri())->toBe('https://sandbox-api.paddle.com/transactions');
        expect($request->getHeaderLine('Authorization'))->toBe('Bearer pdl_sdbx_apikey_test');
        expect($request->getHeaderLine('Paddle-Version'))->toBe('1');
        expect(json_decode((string) $request->getBody(), true))->toBe(['items' => [['price_id' => 'pri_01', 'quantity' => 1]]]);
    });

    test('an empty body is sent as a JSON object', function () {
        $history = [];
        $provider = paddleProvider([paddleJson(201, ['data' => ['id' => 'cpls_01']])], $history);

        $provider->post('/customers/ctm_01/portal-sessions');

        expect((string) $history[0]['request']->getBody())->toBe('{}');
    });

    test('a null value survives in a patch', function () {
        $history = [];
        $provider = paddleProvider([paddleJson(200, ['data' => ['id' => 'sub_01']])], $history);

        $provider->patch('/subscriptions/sub_01', ['scheduled_change' => null]);

        expect($history[0]['request']->getMethod())->toBe('PATCH');
        expect((string) $history[0]['request']->getBody())->toBe('{"scheduled_change":null}');
    });

    test('a query is added to a get', function () {
        $history = [];
        $provider = paddleProvider([paddleJson(200, ['data' => [['id' => 'ctm_01']]])], $history);

        $customers = $provider->get('/customers', ['email' => 'jo+test@example.com']);

        expect($customers[0]['id'])->toBe('ctm_01');
        expect($history[0]['request']->getUri()->getQuery())->toBe('email=jo%2Btest%40example.com');
    });

    test('a refusal throws with the detail, status and code from Paddle', function () {
        $history = [];
        $provider = paddleProvider([
            paddleJson(409, ['error' => ['type' => 'request_error', 'code' => 'customer_already_exists', 'detail' => 'customer email conflicts with customer of id ctm_01']]),
        ], $history);

        try {
            $provider->post('/customers', ['email' => 'jo@example.com']);
            $thrown = null;
        } catch (Exception $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(Exception::class);
        expect($thrown->status())->toBe(409);
        expect($thrown->errorCode())->toBe('customer_already_exists');
        expect($thrown->getMessage())->toBe('customer email conflicts with customer of id ctm_01');
    });

    test('an answer that is not JSON throws', function () {
        $history = [];
        $provider = paddleProvider([new Response(502, [], '<html>Bad gateway</html>')], $history);

        expect(fn () => $provider->get('/transactions/txn_01'))->toThrow(Exception::class, 'Paddle did not answer.');
    });

    test('a request is never sent without an API key', function () {
        $history = [];
        $provider = paddleProvider([paddleJson(200, ['data' => []])], $history, []);

        expect(fn () => $provider->get('/transactions/txn_01'))->toThrow(Exception::class);
        expect($history)->toBe([]);
    });
});

describe('sandbox and live', function () {
    test('a sandbox key means the sandbox', function () {
        expect((new Provider(['secrets.apiKey' => 'pdl_sdbx_apikey_01abc']))->isSandbox())->toBeTrue();
        expect((new Provider(['secrets.apiKey' => 'pdl_live_apikey_01abc']))->isSandbox())->toBeFalse();
    });

    test('the sandbox setting wins over the key', function () {
        expect((new Provider(['secrets.apiKey' => 'pdl_live_apikey_01abc', 'sandbox' => true]))->isSandbox())->toBeTrue();
        expect((new Provider(['secrets.apiKey' => 'pdl_sdbx_apikey_01abc', 'sandbox' => 'false']))->isSandbox())->toBeFalse();
    });
});

describe('reading a transaction', function () {
    test('paid and completed are paid', function () {
        foreach (['paid', 'completed'] as $status) {
            $transaction = new Transaction(['id' => 'txn_01', 'status' => $status]);

            expect($transaction->payment_status)->toBe('paid');
            expect($transaction->status)->toBe('completed');
        }
    });

    test('draft, ready, billed and past due are open and unpaid', function () {
        foreach (['draft', 'ready', 'billed', 'past_due', ''] as $status) {
            $transaction = new Transaction(['id' => 'txn_01', 'status' => $status]);

            expect($transaction->payment_status)->toBe('unpaid');
            expect($transaction->status)->toBe('open');
        }
    });

    test('canceled is closed and unpaid', function () {
        $transaction = new Transaction(['id' => 'txn_01', 'status' => 'canceled']);

        expect($transaction->payment_status)->toBe('unpaid');
        expect($transaction->status)->toBe('expired');
    });

    test('the checkout link, total, customer and custom data are read', function () {
        $transaction = new Transaction([
            'id' => 'txn_01',
            'status' => 'ready',
            'customer_id' => 'ctm_01',
            'currency_code' => 'USD',
            'custom_data' => ['order' => 'order_1'],
            'checkout' => ['url' => 'https://app.test/billing/checkout?_ptxn=txn_01'],
            'details' => ['totals' => ['grand_total' => '1200']],
        ]);

        expect($transaction->url)->toBe('https://app.test/billing/checkout?_ptxn=txn_01');
        expect($transaction->amount)->toBe(1200);
        expect($transaction->customer)->toBe('ctm_01');
        expect($transaction->metadata)->toBe(['order' => 'order_1']);
        expect($transaction->subscription)->toBeNull();
    });

    test('a subscription checkout stands in for its subscription until Paddle makes one', function () {
        $pending = new Transaction(['id' => 'txn_01', 'status' => 'paid', 'custom_data' => ['tier_id' => 'pri_01']]);
        $created = new Transaction(['id' => 'txn_01', 'status' => 'completed', 'subscription_id' => 'sub_01', 'custom_data' => ['tier_id' => 'pri_01']]);

        expect($pending->subscription)->toBe('txn_01');
        expect($created->subscription)->toBe('sub_01');
    });

    test('paid() needs the status, the total and the currency to match', function () {
        $data = ['id' => 'txn_01', 'status' => 'completed', 'currency_code' => 'USD', 'details' => ['totals' => ['grand_total' => '1200']]];

        expect((new Transaction($data))->paid(1200, 'usd'))->toBeTrue();
        expect((new Transaction($data))->paid(1000, 'USD'))->toBeFalse();
        expect((new Transaction($data))->paid(1200, 'EUR'))->toBeFalse();
        expect((new Transaction(array_merge($data, ['status' => 'ready'])))->paid(1200, 'USD'))->toBeFalse();
    });
});

describe('tiers and prices', function () {
    test('each period price becomes its own entry in the lowest denomination', function () {
        $prices = Paddle::tierPrices([
            ['name' => 'Starter', 'trialDays' => 5, 'price.monthly' => 19.99, 'price.yearly' => 200],
        ], 'usd');

        expect(array_keys($prices))->toBe(['Starter:monthly', 'Starter:yearly']);
        expect($prices['Starter:monthly']['amount'])->toBe(1999);
        expect($prices['Starter:monthly']['billingPeriod'])->toBe('monthly');
        expect($prices['Starter:monthly']['currency'])->toBe('usd');
        expect($prices['Starter:yearly']['amount'])->toBe(20000);
    });

    test('yen and won are counted in whole units', function () {
        expect(Paddle::minorUnits(1500, 'JPY'))->toBe(1500);
        expect(Paddle::minorUnits(9900, 'krw'))->toBe(9900);
        expect(Paddle::minorUnits(19.99, 'USD'))->toBe(1999);
    });

    test('a recurring tier becomes a price with a billing cycle and a trial', function () {
        $tier = Paddle::tierPrices([['name' => 'Starter', 'trialDays' => 5, 'price.monthly' => 10]], 'USD')['Starter:monthly'];

        expect(Paddle::pricePayload($tier, 'pro_01'))->toBe([
            'product_id' => 'pro_01',
            'description' => 'Starter (Monthly)',
            'name' => 'Monthly',
            'unit_price' => ['amount' => '1000', 'currency_code' => 'USD'],
            'quantity' => ['minimum' => 1, 'maximum' => 1],
            'billing_cycle' => ['interval' => 'month', 'frequency' => 1],
            'trial_period' => ['interval' => 'day', 'frequency' => 5],
        ]);
    });

    test('a one-time tier becomes a price with no billing cycle', function () {
        $tier = Paddle::tierPrices([['name' => 'Lifetime', 'trialDays' => 5, 'price' => 300]], 'USD')['Lifetime:one-time'];
        $payload = Paddle::pricePayload($tier, 'pro_02');

        expect($payload['unit_price'])->toBe(['amount' => '30000', 'currency_code' => 'USD']);
        expect($payload)->not->toHaveKey('billing_cycle');
        expect($payload)->not->toHaveKey('trial_period');
    });
});

describe('changing a subscription', function () {
    test('an active subscription is prorated straight away', function () {
        $history = [];
        $paddle = paddleSubscriber([
            paddleJson(200, ['data' => ['id' => 'sub_01', 'status' => 'active']]),
            paddleJson(200, ['data' => ['id' => 'sub_01']]),
        ], $history);

        expect($paddle->changeSubscription(['id' => 'pri_pro']))->toBeTrue();
        expect(end($history)['request']->getMethod())->toBe('PATCH');
        expect(end($history)['request']->getUri()->getPath())->toBe('/subscriptions/sub_01');
        expect(json_decode((string) end($history)['request']->getBody(), true))->toBe([
            'items' => [['price_id' => 'pri_pro', 'quantity' => 1]],
            'proration_billing_mode' => 'prorated_immediately',
        ]);
        expect(db()->select('subscriptions')->first()['plan_id'])->toBe('pri_pro');
    });

    test('an active subscription uses the proration that was asked for', function () {
        $history = [];
        $paddle = paddleSubscriber([
            paddleJson(200, ['data' => ['id' => 'sub_01', 'status' => 'active']]),
            paddleJson(200, ['data' => ['id' => 'sub_01']]),
        ], $history);

        $paddle->changeSubscription(['id' => 'pri_pro', 'proration' => 'full_immediately']);

        expect(json_decode((string) end($history)['request']->getBody(), true)['proration_billing_mode'])->toBe('full_immediately');
    });

    test('a trial is moved without billing, whatever proration was asked for', function () {
        foreach ([[], ['proration' => 'full_immediately']] as $options) {
            $history = [];
            $paddle = paddleSubscriber([
                paddleJson(200, ['data' => ['id' => 'sub_01', 'status' => 'trialing']]),
                paddleJson(200, ['data' => ['id' => 'sub_01']]),
            ], $history);

            expect($paddle->changeSubscription(['id' => 'pri_pro'] + $options))->toBeTrue();
            expect(json_decode((string) end($history)['request']->getBody(), true)['proration_billing_mode'])->toBe('do_not_bill');
            expect(db()->select('subscriptions')->first()['plan_id'])->toBe('pri_pro');
        }
    });

    test('nothing changes when the subscription cannot be read', function () {
        $history = [];
        $paddle = paddleSubscriber([paddleJson(404, ['error' => ['detail' => 'Not found']])], $history);

        expect($paddle->changeSubscription(['id' => 'pri_pro']))->toBeFalse();
        expect($paddle->errors())->toBe(['Not found']);
        expect($history)->toHaveCount(1);
        expect(db()->select('subscriptions')->first()['plan_id'])->toBe('pri_starter');
    });
});
