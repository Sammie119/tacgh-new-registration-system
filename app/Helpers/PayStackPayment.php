<?php

namespace App\Helpers;

use App\Exceptions\PaystackException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Paystack API client. Every call either returns Paystack's decoded
 * reply ({status: true, data: ...}) or throws PaystackException - it never
 * lets a raw HTTP error reach the registrant.
 */
class PayStackPayment
{
    /** @param  int  $timeout  seconds per request (background follow-ups use a shorter one) */
    public function __construct(private int $timeout = 30) {}

    private function client(): PendingRequest
    {
        $client = Http::baseUrl(rtrim((string) config('services.paystack.payment_url', 'https://api.paystack.co'), '/'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->timeout($this->timeout);

        // As before: skip TLS verification only on a local machine.
        return App::isLocal() ? $client->withoutVerifying() : $client;
    }

    /** Start a checkout. Returns the payload unchanged when there's nothing to charge. */
    public function initializeTransaction(array $data)
    {
        if (($data['amount'] ?? 0) <= 0) {
            return $data;
        }

        return $this->send('post', '/transaction/initialize', $data, 'initialize');
    }

    public function verifyTransaction($reference)
    {
        return $this->send('get', '/transaction/verify/'.rawurlencode((string) $reference), [], 'verify');
    }

    /** One page of transactions, e.g. ['status' => 'success', 'from' => ..., 'to' => ..., 'perPage' => 100, 'page' => 1]. */
    public function listTransactions(array $query)
    {
        return $this->send('get', '/transaction', $query, 'list');
    }

    private function send(string $method, string $uri, array $payload, string $action): array
    {
        try {
            $response = $this->client()->{$method}($uri, $payload);
        } catch (ConnectionException $e) {
            Log::error("Paystack {$action}: could not connect", ['uri' => $uri, 'error' => $e->getMessage()]);

            throw new PaystackException('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        $body = $response->json() ?? [];

        if ($response->failed() || ! ($body['status'] ?? false)) {
            Log::error("Paystack {$action} refused", [
                'uri' => $uri,
                'http_status' => $response->status(),
                'reference' => $payload['reference'] ?? null,
                'reply' => $body ?: $response->body(),
            ]);

            throw new PaystackException($body['message'] ?? "Paystack returned HTTP {$response->status()}");
        }

        return $body;
    }
}
