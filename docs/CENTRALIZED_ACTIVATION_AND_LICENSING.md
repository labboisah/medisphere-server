# Centralized Activation And Licensing

## Decision

MediSphere no longer manages superadmin, agents, clients, plans, subscription activation, or license activation inside the local hospital installation.

Those responsibilities belong to the centralized MediSphere platform called kernelbridge.

## Local Hospital System Responsibilities

The local hospital system should keep only:

- Hospital administrator and staff users
- Hospital roles and permissions
- Local module enforcement based on received activation data
- Hospital operational data
- Optional sync/activation records pushed from the central platform

## Central Platform Responsibilities

The central platform should manage:

- Agents and partners
- Client profiles
- Subscription plans
- Activation invoices
- Activation payments
- License keys
- Enabled modules per client
- Enterprise branch entitlements

## Local Tables Kept

The local system still keeps license enforcement tables that may be populated by activation/sync:

```text
client_licenses
client_enabled_modules
module_user_access
```

## Removed Local Platform Screens

These screens were removed from the local hospital app:

- Client Management
- Agent Management
- Plans Management
- License Management
- Superadmin dashboard

## Removed Local Role

The local app no longer seeds:

```text
superadmin
```

The highest local role is:

```text
administrator
```

## MediSphere platform-account activation

MediSphere owns the platform-account activation screen. The installation administrator enters the code issued for the registered server and its Platform installation ID when the code is bound to that server. The server delegates code exchange, signature verification, local credential storage, periodic verification, and deactivation to the KernelBridge licensing SDK; KernelBridge remains authoritative for activation, entitlements, expiry, and renewal.

The Ed25519-signed installation snapshot carries the account's primary and selected packages, package configuration, features, and entitlements. The SDK preserves that verified data in the local cache for the installation setup screen and module gates. Older snapshots may omit package metadata and remain compatible. Runtime module access is still decided by signed entitlement grants; package names and display configuration are not authorization keys. User roles, permissions, and tenant/resource authorization remain independent.

The MediSphere catalog in `config/entitlement_framework.php` defines stable `medisphere.module.*` capability keys and exports the shared catalog structure through `ProductEntitlementService::catalog()`. When the verified snapshot contains `entitlement_framework`, those grants are authoritative and missing keys are denied; MediSphere never falls back to legacy flat module entitlements for that snapshot. Older snapshots without the extension continue using the existing flat module keys. Keep `ENTITLEMENT_FRAMEWORK_SNAPSHOT_ENABLED` disabled until the matching catalog is published and Direct plan mappings are populated in KernelBridge. Plans and package display labels are not runtime authorization keys.

Installation administrators can view safe source/revision, last verification, snapshot age, and offline-window diagnostics on Installation Setup. API denials use stable codes such as `missing_capability`, `license_unavailable`, `stale_snapshot`, and `temporary_licensing_service_outage`; diagnostics do not include credentials or signed payloads.

The current MediSphere installation has no canonical branch-usage counter or transactional branch-creation boundary, so `branch_management` is a capability only; this pilot does not invent or enforce a numeric branch limit. Define and test a product-owned atomic usage check before publishing any limit grant. Platform-account broker/outbox delivery is also out of scope for this direct installation pilot.

Composer resolves `kernelbridge/licensing-client-laravel` from the `laravel-package` branch of `labboisah/kernelbridge-license`; `composer.lock` pins the exact upstream commit, so installs do not require a sibling checkout. This branch is not yet a production release. Use a reviewed, tagged package release before production deployment.

The tests use generated test signing keys and a fake KernelBridge response, so they do not prove a real account activation. The local MediSphere environment now trusts the active KernelBridge Ed25519 public key through `KERNELBRIDGE_ENTITLEMENT_PUBLIC_KEYS`, indexed by key ID; this key was checked against the configured KernelBridge signer. Provision the matching trusted public key for every deployment before activation and update the map before any signing-key rotation. Unknown keys fail closed.

The new installation-credential migration is pending on the configured MediSphere database. It has not been applied. Do not apply it to a live/customer installation until a non-production backup, upgrade test, and rollback procedure are approved. Keep the legacy activation route available during migration.

See the SDK repository's [improvement plan](../../kernelbridge-license/docs/SDK_IMPROVEMENT_PLAN.md) for the pilot results and remaining release gates.

For the staged shadow rollout, monitoring signals, key-rotation and outage response, and rollback checklist, see KernelBridge's [Entitlement Framework Pilot Runbook](../../kernelbridge/docs/ENTITLEMENT_FRAMEWORK_PILOT_RUNBOOK.md). The current MediSphere integration is not approved for structured-snapshot rollout: publish matching Direct plan mappings and complete the product-side atomic usage-limit boundary before enabling that flag.
