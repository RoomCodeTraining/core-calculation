<?php

namespace App\Services\Wave;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WaveCheckoutService
{
    protected string $baseUrl;

    protected string $apiKey;

    protected string $successUrl;

    protected string $errorUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.wave.base_url', 'https://api.wave.com/v1'), '/');
        $this->apiKey = config('services.wave.api_key', '');
        $this->successUrl = config('services.wave.success_url', '');
        $this->errorUrl = config('services.wave.error_url', '');
    }

    /**
     * Create a Wave checkout session.
     *
     * @param  integer  $amount  Amount to charge (e.g. "1000")
     * @param  string|null  $clientReference  Client reference
     * @return Response
     */
    public function createCheckoutSession(
        string $amount,
        ?string $clientReference = null,
        ?string $successUrl = null,
        ?string $errorUrl = null,
    ): Response {
        $payload = array_filter([
            'amount' => $amount,
            'currency' => config('services.wave.currency', 'XOF'),
            'client_reference' => $clientReference,
            'success_url' => $successUrl ?: $this->successUrl,
            'error_url' => $errorUrl ?: $this->errorUrl,
        ], fn ($value) => $value !== null && $value !== '');

        $secret = (string) config('services.wave.signing_secret', '');

        if ($secret === '') {
            throw new \RuntimeException('WAVE_SIGNING_SECRET is not configured.');
        }

        // Sign the exact bytes that are sent: Wave recomputes the HMAC on the raw body.
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . $body, $secret);

        $test = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Wave-Signature' => "t={$timestamp},v1={$signature}",
        ])->withBody($body, 'application/json')
            ->post($this->baseUrl . '/checkout/sessions');

        Log::error($test->json());

        dd($test->json());

        return Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Wave-Signature' => "t={$timestamp},v1={$signature}",
        ])->withBody($body, 'application/json')
            ->post($this->baseUrl . '/checkout/sessions');
    }

    /**
     * Search checkout sessions by client reference.
     *
     * @param  string  $clientReference  Client reference (e.g. "123456")
     * @return Response
     */
    public function searchCheckoutSessions(string $clientReference): Response
    {
        return Http::withHeaders([
            'Authorization' => 'Bearer ' . config('services.wave.search_api_key', ''),
        ])->get($this->baseUrl . '/checkout/sessions/search', [
            'client_reference' => $clientReference,
        ]);
    }

    /**
     * Check if the service is configured (API key present).
     */
    public function isConfigured(): bool
    {
        return ! empty($this->apiKey);
    }
}
