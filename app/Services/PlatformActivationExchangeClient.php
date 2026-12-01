<?php

namespace App\Services;

use App\Exceptions\PlatformActivationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;

final class PlatformActivationExchangeClient
{
    /**
     * @return array{activation_code: string, installation_uuid: string}
     */
    public function exchange(string $platformCode, string $installationUuid, string $email, string $password): array
    {
        $baseUrl = trim((string) config('kernelbridge-licensing.platform_url'));
        $parts = parse_url($baseUrl);
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new LogicException('Platform activation is not configured with a trusted HTTPS URL.');
        }

        $response = Http::acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->withOptions(['allow_redirects' => false])
            ->post(rtrim($baseUrl, '/').'/api/v1/server-activations/exchange', [
                'activation_code' => $platformCode,
                'installation_uuid' => $installationUuid,
                'email' => $email,
                'password' => $password,
            ]);

        if (! $response->successful()) {
            $message = match ($response->status()) {
                401, 403, 404, 422 => 'MediSphere Platform rejected the activation code or account credentials.',
                429 => 'Too many activation attempts. Wait a minute and try again.',
                default => 'MediSphere Platform could not complete activation. Try again later.',
            };

            throw new PlatformActivationException($message);
        }

        $data = $response->json('data');
        if (! is_array($data)
            || ! is_string($data['activation_code'] ?? null)
            || trim($data['activation_code']) === ''
            || ! Str::isUuid($data['installation_uuid'] ?? null)) {
            throw new PlatformActivationException('MediSphere Platform returned an invalid activation response.');
        }

        return [
            'activation_code' => $data['activation_code'],
            'installation_uuid' => strtolower($data['installation_uuid']),
        ];
    }
}
