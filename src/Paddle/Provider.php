<?php

namespace Leaf\Billing\Paddle;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Paddle API client
 * ----
 * Talks to the Paddle Billing API. Sandbox and live are separate hosts,
 * each with its own keys.
 */
class Provider
{
    public const LIVE_URL = 'https://api.paddle.com';
    public const SANDBOX_URL = 'https://sandbox-api.paddle.com';

    protected array $config;

    protected ClientInterface $client;

    protected string $apiKey;

    public function __construct(array $config = [])
    {
        $this->config = $config;
        $this->apiKey = trim((string) ($config['secrets.apiKey'] ?? $config['secrets.secretKey'] ?? ''));

        // a client can be passed in so tests never reach the network
        $this->client = ($config['client'] ?? null) instanceof ClientInterface
            ? $config['client']
            : new Client([
                'base_uri' => $config['provider.url'] ?? ($this->isSandbox() ? static::SANDBOX_URL : static::LIVE_URL),
                'timeout' => 30,
            ]);
    }

    /**
     * Is this connection pointed at Paddle's sandbox? Set `sandbox` in the
     * connection, or leave it out and it is read from the key, since
     * sandbox keys start with `pdl_sdbx_`.
     */
    public function isSandbox(): bool
    {
        if (isset($this->config['sandbox']) && $this->config['sandbox'] !== '') {
            return filter_var($this->config['sandbox'], FILTER_VALIDATE_BOOLEAN);
        }

        return strpos($this->apiKey, '_sdbx_') !== false;
    }

    public function get(string $path, array $query = []): array
    {
        $queryString = http_build_query($query);

        return $this->request('GET', $path . ($queryString ? "?$queryString" : ''));
    }

    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $body);
    }

    public function patch(string $path, array $body): array
    {
        return $this->request('PATCH', $path, $body);
    }

    /**
     * Send a request and return the `data` of the answer
     *
     * @throws Exception when Paddle answers with anything other than 2xx
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        if ($this->apiKey === '') {
            throw new Exception('No Paddle API key is set. Add PADDLE_API_KEY to your environment.', 401);
        }

        $options = [
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => "Bearer {$this->apiKey}",
                'Paddle-Version' => (string) ($this->config['version'] ?? 1),
            ],
        ];

        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            // an empty body must still be a JSON object
            $options['body'] = json_encode($body ?: new \stdClass());
        }

        $response = $this->client->request($method, $path, $options);
        $status = $response->getStatusCode();
        $payload = json_decode((string) $response->getBody(), true);

        if (!is_array($payload)) {
            $payload = [];
        }

        if ($status < 200 || $status >= 300) {
            $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];

            throw new Exception(
                is_string($error['detail'] ?? null) ? $error['detail'] : 'Paddle did not answer.',
                $status,
                is_string($error['code'] ?? null) ? $error['code'] : null
            );
        }

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }
}
