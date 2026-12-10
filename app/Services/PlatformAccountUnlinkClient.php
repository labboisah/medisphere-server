<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use KernelBridge\LicensingClient\Exceptions\KernelBridgeApiException;
use KernelBridge\LicensingClient\Exceptions\KernelBridgeUnavailableException;
use LogicException;

final class PlatformAccountUnlinkClient
{
    /**
     * @return array{link_uuid: string, business_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int}
     */
    public function unlink(string $credential): array
    {
        $apiUrl = rtrim((string) config('kernelbridge-licensing.api_url', ''), '/');
        $productCode = strtoupper(trim((string) config('kernelbridge-licensing.product_code', '')));
        if ($apiUrl === '' || $productCode === '' || $credential === '') {
            throw new LogicException('Platform account unlinking requires an installation credential, product code, and KernelBridge API URL.');
        }

        try {
            $response = Http::baseUrl($apiUrl)
                ->withoutRedirecting()
                ->acceptJson()
                ->asJson()
                ->withToken($credential)
                ->withHeaders(['X-KernelBridge-Product' => $productCode])
                ->connectTimeout((int) config('kernelbridge-licensing.connect_timeout_seconds', 3))
                ->timeout((int) config('kernelbridge-licensing.timeout_seconds', 10))
                ->post('/installations/unlink-platform-account');
        } catch (ConnectionException $exception) {
            throw new KernelBridgeUnavailableException('KernelBridge licensing is temporarily unavailable.', previous: $exception);
        }

        return $this->data($response);
    }

    /**
     * @return array{link_uuid: string, business_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int}
     */
    private function data(Response $response): array
    {
        if ($response->serverError()) {
            throw new KernelBridgeUnavailableException('KernelBridge licensing is temporarily unavailable.');
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new KernelBridgeUnavailableException('KernelBridge returned an unreadable licensing response.');
        }
        if (! $response->successful() || ($body['success'] ?? false) !== true || ! is_array($body['data'] ?? null)) {
            $error = is_array($body['error'] ?? null) ? $body['error'] : [];
            throw new KernelBridgeApiException(
                (string) ($error['message'] ?? 'KernelBridge rejected the account unlink request.'),
                (string) ($error['code'] ?? 'platform_account_unlink_rejected'),
                $response->status(),
            );
        }

        $data = $body['data'];
        if (! is_string($data['link_uuid'] ?? null)
            || ! is_string($data['business_uuid'] ?? null)
            || ($data['status'] ?? null) !== 'revoked'
            || ! is_int($data['installations_revoked'] ?? null)
            || ! is_int($data['activation_codes_revoked'] ?? null)
            || $data['installations_revoked'] < 0
            || $data['activation_codes_revoked'] < 0) {
            throw new KernelBridgeUnavailableException('KernelBridge returned an invalid account unlink response.');
        }

        return [
            'link_uuid' => $data['link_uuid'],
            'business_uuid' => $data['business_uuid'],
            'status' => $data['status'],
            'installations_revoked' => $data['installations_revoked'],
            'activation_codes_revoked' => $data['activation_codes_revoked'],
        ];
    }
}
