<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CarrierClient
{
    private string $baseUrl;
    private string $appId;
    private string $password;
    private string $shortcode;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('carrier.base_url'), '/');
        $this->appId = (string) config('carrier.app_id');
        $this->password = (string) config('carrier.password');
        $this->shortcode = (string) config('carrier.shortcode');
    }

    public function sendSubscription(string $subscriberId, string $action): array
    {
        return $this->post('/subscription/send', [
            'version' => '1.0',
            'action' => $action,
            'subscriberId' => $subscriberId,
        ]);
    }

    public function sendSms(string $subscriberId, string $message): array
    {
        return $this->post('/sms/send', [
            'version' => '1.0',
            'sourceAddress' => $this->shortcode,
            'destinationAddresses' => [$subscriberId],
            'message' => $message,
            'encoding' => '0',
        ]);
    }

    public function directDebit(string $subscriberId, string $externalTrxId, string $amount, string $currency): array
    {
        return $this->post('/caas/direct/debit', [
            'externalTrxId' => $externalTrxId,
            'subscriberId' => $subscriberId,
            'paymentInstrumentName' => 'Mobile Account',
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    private function post(string $path, array $payload): array
    {
        $fullPayload = array_merge([
            'applicationId' => $this->appId,
            'password' => $this->password,
        ], $payload);

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->asJson()
                ->post($this->baseUrl . $path, $fullPayload);

            if ($response->serverError()) {
                return ['statusCode' => 'NETWORK_ERROR', 'statusDetail' => 'HTTP ' . $response->status()];
            }

            return $response->json() ?? ['statusCode' => 'NETWORK_ERROR', 'statusDetail' => 'Empty JSON'];
        } catch (ConnectionException $e) {
            Log::warning('Carrier connection failed', [
                'path' => $path,
                'payload' => Arr::except($payload, ['password', 'applicationId']),
                'error' => $e->getMessage(),
            ]);

            return ['statusCode' => 'NETWORK_ERROR', 'statusDetail' => 'Connection error'];
        }
    }
}
