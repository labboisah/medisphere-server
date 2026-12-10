<?php

namespace App\Http\Controllers;

use App\Exceptions\PlatformActivationException;
use App\Services\InstallationBinding;
use App\Services\InstallationOnboarding;
use App\Services\LicensingConnection;
use App\Services\PlatformAccountUnlinkClient;
use App\Services\PlatformActivationExchangeClient;
use App\Services\ProductEntitlementService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use KernelBridge\LicensingClient\Exceptions\KernelBridgeApiException;
use KernelBridge\LicensingClient\Exceptions\KernelBridgeUnavailableException;
use KernelBridge\LicensingClient\Services\LicenseActivationService;
use KernelBridge\LicensingClient\Services\LicenseCacheService;
use KernelBridge\LicensingClient\Services\LicenseVerificationService;
use LogicException;

class InstallationActivationController extends Controller
{
    public function show(
        Request $request,
        LicenseCacheService $cache,
        InstallationOnboarding $onboarding,
    ) {
        if ($cache->hasUsableLicense() && ($onboarding->completed() || $onboarding->hasAdministrator() || $onboarding->hasGrant($request))) {
            return redirect($onboarding->completed() ? '/' : route('installation.setup'));
        }

        return $this->platformActivation($request, $cache, $onboarding);
    }

    public function platformAccount(Request $request, LicenseCacheService $cache, InstallationOnboarding $onboarding)
    {
        if ($cache->hasUsableLicense()) {
            return redirect()->route('kernelbridge.license.show');
        }

        return $this->platformActivation($request, $cache, $onboarding);
    }

    private function platformActivation(Request $request, LicenseCacheService $cache, InstallationOnboarding $onboarding)
    {
        return view('installation.platform-activation', [
            'platformActivationUrl' => $this->platformActivationUrl(),
            'platformConfigured' => $this->platformConfigured(),
            'needsLogin' => $onboarding->hasAdministrator() && ! $request->user()?->is_installation_admin,
            'canVerifyExistingActivation' => $request->user()?->is_installation_admin === true,
        ]);
    }

    private function platformActivationUrl(): ?string
    {
        return $this->trustedHttpsUrl(config('kernelbridge-licensing.portal_urls.platform_activation'))
            ?? $this->trustedHttpsUrl(config('kernelbridge-licensing.platform_url'));
    }

    private function platformConfigured(): bool
    {
        return $this->trustedHttpsUrl(config('kernelbridge-licensing.platform_url')) !== null;
    }

    private function trustedHttpsUrl(mixed $url): ?string
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        return $url;
    }

    public function activateFromPlatform(
        Request $request,
        PlatformActivationExchangeClient $platform,
        LicenseActivationService $activation,
        LicenseCacheService $cache,
        InstallationOnboarding $onboarding,
        InstallationBinding $binding,
    ) {
        if ($onboarding->hasAdministrator()) {
            if (! $request->user()) {
                return redirect()->guest(route('login'));
            }
            abort_unless($request->user()->is_installation_admin, 403);
        }

        $validator = Validator::make($request->all(), [
            'platform_code' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return back()
                ->withErrors($validator)
                ->withInput($request->except(['platform_code', 'email', 'password']));
        }

        $data = $validator->validated();
        try {
            $exchange = $platform->exchange(
                trim($data['platform_code']),
                $data['email'],
                $data['password'],
            );
            $binding->bind($exchange['installation_uuid']);
            $activation->activateWithCode($exchange['activation_code'], $data['device_name'] ?? config('app.name'));
            if (! $cache->hasUsableLicense()) {
                return back()->withErrors(['platform_code' => 'The subscription is not active. Settle its invoice and try again.']);
            }
        } catch (PlatformActivationException $exception) {
            return back()->withErrors(['platform_code' => $exception->getMessage()]);
        } catch (ValidationException $exception) {
            return back()
                ->withErrors($exception->errors())
                ->withInput($request->except(['platform_code', 'email', 'password']));
        } catch (ConnectionException) {
            return back()->withErrors(['platform_code' => 'Could not connect to MediSphere Platform. Check the configured Platform URL and try again.']);
        } catch (KernelBridgeUnavailableException $exception) {
            Log::warning('KernelBridge activation API unavailable', [
                'host' => parse_url((string) config('kernelbridge-licensing.api_url'), PHP_URL_HOST),
                'cause' => $exception->getPrevious()?->getMessage(),
            ]);

            return back()->withErrors(['platform_code' => 'KernelBridge activation is temporarily unavailable. Check KERNELBRIDGE_API_URL and the Server logs before trying again.']);
        } catch (KernelBridgeApiException $exception) {
            return back()->withErrors(['platform_code' => $exception->getMessage()]);
        } catch (LogicException $exception) {
            return back()->withErrors([
                'platform_code' => $exception->getMessage() ?: 'Platform activation is not configured. Ask the deployment administrator to verify the HTTPS Platform URL and KernelBridge settings.',
            ]);
        }

        $onboarding->grant($request);

        return redirect($onboarding->completed() ? '/' : route('installation.setup'));
    }

    public function activate(Request $request, LicenseActivationService $activation, LicenseCacheService $cache, InstallationOnboarding $onboarding)
    {
        if ($onboarding->hasAdministrator()) {
            if (! $request->user()) {
                return redirect()->guest(route('login'));
            }
            abort_unless($request->user()->is_installation_admin, 403);
        }
        $data = $request->validate([
            'activation_code' => ['required_without:license_key', 'string', 'max:255'],
            'license_key' => ['required_without:activation_code', 'string', 'max:255'],
            'installation_uuid' => ['nullable', 'string', 'max:36', 'missing_with:license_key'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'server_url' => ['sometimes', 'required', 'url:http,https', 'max:2048'],
        ]);
        $connection = app(LicensingConnection::class);
        $serverUrl = $connection->select($data['server_url'] ?? null);
        if (filled($data['activation_code'] ?? null) && filled($data['installation_uuid'] ?? null)) {
            app(InstallationBinding::class)->bind($data['installation_uuid']);
        }
        try {
            if (filled($data['activation_code'] ?? null)) {
                $activation->activateWithCode($data['activation_code'], $data['device_name'] ?? config('app.name'));
            } else {
                $activation->activate($data['license_key'], $data['device_name'] ?? config('app.name'));
            }
            if (! $cache->hasUsableLicense()) {
                return back()->withErrors([
                    (filled($data['activation_code'] ?? null) ? 'activation_code' : 'license_key') => 'The subscription is not active. Settle its invoice and try again.',
                ]);
            }
        } catch (KernelBridgeUnavailableException $exception) {
            return back()->withInput($request->only('server_url', 'device_name'))->withErrors([
                (filled($data['activation_code'] ?? null) ? 'activation_code' : 'license_key') => 'The licensing service at '.$serverUrl.' could not complete the request. Check the address and that KernelBridge is running. The server may also be returning an internal error.',
            ]);
        } catch (KernelBridgeApiException $exception) {
            return back()->withErrors([
                (filled($data['activation_code'] ?? null) ? 'activation_code' : 'license_key') => $exception->getMessage(),
            ]);
        } catch (\LogicException $exception) {
            return back()->withErrors([
                (filled($data['activation_code'] ?? null) ? 'activation_code' : 'license_key') => $exception->getMessage() ?: 'The installation licensing connection is not configured. Ask the deployment administrator to verify the KernelBridge API URL and trusted entitlement signing keys.',
            ]);
        }
        $connection->save($serverUrl);
        $onboarding->grant($request);

        return redirect($onboarding->completed() ? '/' : route('installation.setup'));
    }

    public function refresh(Request $request, LicenseVerificationService $verification)
    {
        abort_unless($request->user()?->is_installation_admin, 403);
        try {
            $state = $verification->verify(true);
        } catch (KernelBridgeApiException|KernelBridgeUnavailableException $exception) {
            return back()->withErrors(['license_key' => $exception->getMessage()]);
        }

        return redirect()->route('admin.installation')->with('kernelbridge_license_status', 'Subscription checked. Last verified: '.$state->last_successful_verification_at?->toDateTimeString().'. Cached access is retained during a temporary connection outage.');
    }

    public function deactivate(Request $request, LicenseVerificationService $verification)
    {
        abort_unless($request->user()?->is_installation_admin, 403);
        $verification->deactivate();

        return redirect()->route('kernelbridge.license.show');
    }

    public function unlinkPlatformAccount(
        Request $request,
        LicenseCacheService $cache,
        ProductEntitlementService $entitlements,
        PlatformAccountUnlinkClient $unlinkClient,
    ) {
        abort_unless($request->user()?->is_installation_admin, 403);

        $diagnostics = $entitlements->diagnostics();
        if (($diagnostics['activation_source'] ?? null) !== 'platform_account'
            || ($diagnostics['signature_verified'] ?? false) !== true) {
            return back()->withErrors([
                'platform_account_link' => 'This installation has no verified MediSphere Platform account link to unlink.',
            ]);
        }

        $state = $cache->state();
        if ($state->credential_kind !== 'installation_bearer' || ! filled($state->encrypted_installation_credential)) {
            return back()->withErrors([
                'platform_account_link' => 'The installation credential is unavailable. The account remains linked.',
            ]);
        }

        try {
            $result = $unlinkClient->unlink($state->encrypted_installation_credential);
        } catch (KernelBridgeUnavailableException $exception) {
            Log::warning('KernelBridge platform account unlink API unavailable', [
                'host' => parse_url((string) config('kernelbridge-licensing.api_url'), PHP_URL_HOST),
                'cause' => $exception->getPrevious()?->getMessage(),
            ]);

            return back()->withErrors([
                'platform_account_link' => 'Could not confirm the unlink with KernelBridge. Local access has not been cleared; try again when the service is available.',
            ]);
        } catch (KernelBridgeApiException $exception) {
            return back()->withErrors(['platform_account_link' => $exception->getMessage()]);
        } catch (LogicException $exception) {
            return back()->withErrors([
                'platform_account_link' => $exception->getMessage() ?: 'Platform account unlinking is not configured. The account remains linked.',
            ]);
        }

        $cache->reset();

        return redirect()->route('kernelbridge.license.show')->with(
            'kernelbridge_license_status',
            'The MediSphere Platform account was unlinked. KernelBridge revoked '
                .$result['installations_revoked'].' linked installation(s) and '
                .$result['activation_codes_revoked'].' unused activation code(s). This server is deactivated. Relink the business in the Platform portal before activating a replacement installation.',
        );
    }
}
