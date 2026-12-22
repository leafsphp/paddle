<?php

declare(strict_types=1);

use Leaf\Billing\Paddle;

const PADDLE_SECRET = 'pdl_ntfset_01gkdsdmsecretfortests_Kjh5ZXtsV7gRqmQ';
const PADDLE_PAYLOAD = '{"event_id":"evt_01","event_type":"transaction.completed","occurred_at":"2026-12-22T10:00:00.000000Z","notification_id":"ntf_01","data":{"id":"txn_01","status":"completed","customer_id":"ctm_01","subscription_id":"sub_01","custom_data":{"user_id":"7"}}}';
const PADDLE_NOW = 1760270400;

function paddleHeader(string $payload = PADDLE_PAYLOAD, string $secret = PADDLE_SECRET, int $time = PADDLE_NOW): string
{
    return "ts=$time;h1=" . hash_hmac('sha256', $time . ':' . $payload, $secret);
}

describe('verifying a webhook', function () {
    $connection = ['secrets.webhook' => PADDLE_SECRET];

    test('a signature made with the destination secret is accepted', function () use ($connection) {
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, paddleHeader(), $connection, PADDLE_NOW))->toBeTrue();
    });

    test('a signature made with another secret is rejected', function () use ($connection) {
        $header = paddleHeader(PADDLE_PAYLOAD, 'some-other-secret');

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $connection, PADDLE_NOW))->toBeFalse();
    });

    test('a changed body is rejected', function () use ($connection) {
        $changed = str_replace('txn_01', 'txn_02', PADDLE_PAYLOAD);

        expect(Paddle::verifyWebhook($changed, paddleHeader(), $connection, PADDLE_NOW))->toBeFalse();
    });

    test('a changed timestamp is rejected', function () use ($connection) {
        $header = str_replace('ts=' . PADDLE_NOW, 'ts=' . (PADDLE_NOW + 1), paddleHeader());

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $connection, PADDLE_NOW))->toBeFalse();
    });

    test('a request outside the time window is rejected', function () use ($connection) {
        $old = paddleHeader(PADDLE_PAYLOAD, PADDLE_SECRET, PADDLE_NOW - 31);
        $early = paddleHeader(PADDLE_PAYLOAD, PADDLE_SECRET, PADDLE_NOW + 31);

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $old, $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $early, $connection, PADDLE_NOW))->toBeFalse();
    });

    test('a request inside the time window is accepted', function () use ($connection) {
        $header = paddleHeader(PADDLE_PAYLOAD, PADDLE_SECRET, PADDLE_NOW - 29);

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $connection, PADDLE_NOW))->toBeTrue();
    });

    test('the window can be set on the connection', function () {
        $header = paddleHeader(PADDLE_PAYLOAD, PADDLE_SECRET, PADDLE_NOW - 6);
        $strict = ['secrets.webhook' => PADDLE_SECRET, 'webhook.tolerance' => 5];

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $strict, PADDLE_NOW))->toBeFalse();
    });

    test('a missing or malformed header is rejected', function () use ($connection) {
        $signature = hash_hmac('sha256', PADDLE_NOW . ':' . PADDLE_PAYLOAD, PADDLE_SECRET);

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, null, $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, '', $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, "h1=$signature", $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, 'ts=' . PADDLE_NOW, $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, "ts=now;h1=$signature", $connection, PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $signature, $connection, PADDLE_NOW))->toBeFalse();
    });

    test('two timestamps in one header are rejected', function () use ($connection) {
        $header = 'ts=' . (PADDLE_NOW - 1000) . ';' . paddleHeader();

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $connection, PADDLE_NOW))->toBeFalse();
    });

    test('nothing is accepted when no secret is set', function () {
        $header = paddleHeader(PADDLE_PAYLOAD, '');

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, [], PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, ['secrets.webhook' => ''], PADDLE_NOW))->toBeFalse();
        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, ['secrets.webhook' => null], PADDLE_NOW))->toBeFalse();
    });

    test('any matching h1 is accepted while a secret is rotated', function () use ($connection) {
        $stale = hash_hmac('sha256', PADDLE_NOW . ':' . PADDLE_PAYLOAD, 'old-secret');
        $header = 'ts=' . PADDLE_NOW . ";h1=$stale;h1=" . hash_hmac('sha256', PADDLE_NOW . ':' . PADDLE_PAYLOAD, PADDLE_SECRET);

        expect(Paddle::verifyWebhook(PADDLE_PAYLOAD, $header, $connection, PADDLE_NOW))->toBeTrue();
    });
});

describe('reading a webhook', function () {
    test('a transaction event becomes data.object with metadata and customer', function () {
        $event = Paddle::normalizeEvent(json_decode(PADDLE_PAYLOAD, true));

        expect($event['type'])->toBe('transaction.completed');
        expect($event['id'])->toBe('evt_01');
        expect($event['notification'])->toBe('ntf_01');
        expect($event['created'])->toBe(strtotime('2026-12-22T10:00:00Z'));
        expect($event['data']['object']['id'])->toBe('txn_01');
        expect($event['data']['object']['metadata'])->toBe(['user_id' => '7']);
        expect($event['data']['object']['customer'])->toBe('ctm_01');
        expect($event['data']['object']['subscription_code'])->toBe('sub_01');
    });

    test('a one-time transaction has no subscription to look up', function () {
        $payload = json_decode(PADDLE_PAYLOAD, true);
        $payload['data']['subscription_id'] = null;

        expect(Paddle::normalizeEvent($payload)['data']['object'])->not->toHaveKey('subscription_code');
    });

    test('a subscription event names the plan it is on', function () {
        $event = Paddle::normalizeEvent([
            'event_id' => 'evt_02',
            'event_type' => 'subscription.updated',
            'occurred_at' => '2026-12-22T10:00:00Z',
            'data' => [
                'id' => 'sub_01',
                'status' => 'active',
                'customer_id' => 'ctm_01',
                'custom_data' => null,
                'items' => [['price' => ['id' => 'pri_pro_monthly'], 'quantity' => 1]],
            ],
        ]);

        expect($event['data']['object']['id'])->toBe('sub_01');
        expect($event['data']['object']['metadata'])->toBe([]);
        expect($event['data']['object']['items']['data'][0]['plan']['id'])->toBe('pri_pro_monthly');
        expect($event['data']['object']['items'][0]['quantity'])->toBe(1);
        expect($event['data']['object'])->not->toHaveKey('subscription_code');
    });
});
