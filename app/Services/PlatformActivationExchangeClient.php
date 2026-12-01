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
    public function exchange(string $platformCode, string $email, string $password): array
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

        $apiPrefix = str_ends_with(rtrim($parts['path'] ?? '', '/'), '/api/v1') ? '' : '/api/v1';
        $endpoint = rtrim($baseUrl, '/').$apiPrefix.'/server-activations/exchange';
        $response = Http::acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->withOptions(['allow_redirects' => false])
            ->post($endpoint, [
                'activation_code' => $platformCode,
                'email' => $email,
                'password' => $password,
            ]);

        if (! $response->successful()) {
            $message = match ($response->json('code')) {
                'activation_code_not_found' => 'MediSphere Platform could not find this code. Confirm you entered the latest code issued for this registered server in the same Platform environment.',
                'activation_code_not_issued' => 'This registered installation no longer has an issued Platform activation code. Issue a new code from its Platform installation record.',
                'activation_code_expiry_missing' => 'This Platform activation code has no expiry recorded. Issue a fresh code for this registered installation.',
                'activation_code_expired' => 'This Platform activation code has expired. Issue a fresh code for this registered installation.',
                'activation_code_hash_mismatch' => 'The Platform activation code record could not be verified. Issue a fresh code; if this persists, check that Platform instances share the same APP_KEY and database.',
                'kernelbridge_activation_code_missing' => 'Platform found the code, but its linked KernelBridge activation code is missing. Recover or issue a code from the registered installation.',
                'activation_code_invalid' => 'The Platform activation code is invalid, expired, or was replaced. Issue a new code for this registered server and use the latest one.',
                'invalid_credentials' => 'MediSphere Platform rejected the account email or password.',
                'server_management_forbidden' => 'This Platform account does not have permission to manage the registered server.',
                'license_inactive' => "The organization's linked KernelBridge account is not active.",
                default => match ($response->status()) {
                    401 => 'MediSphere Platform rejected the account email or password.',
                    403 => 'This Platform account is not authorized to manage servers.',
                    404 => 'MediSphere Platform activation endpoint was not found. Check MEDISPHERE_PLATFORM_URL.',
                    409 => "The organization's linked KernelBridge account is not active.",
                    422 => 'MediSphere Platform rejected activation. Check the code and account details.',
                    429 => 'Too many activation attempts. Wait a minute and try again.',
                    default => 'MediSphere Platform could not complete activation. Try again later.',
                },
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
