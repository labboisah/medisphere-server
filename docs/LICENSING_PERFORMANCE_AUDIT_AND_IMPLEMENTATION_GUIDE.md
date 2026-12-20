# Licensing and Entitlement Performance Audit

**Review date:** 19 December 2026  
**Scope:** MediSphere client-side licensing, module entitlement checks, usage-limit checks, and their request lifecycle  
**Review type:** Focused code-path review with a small local runtime probe  
**Status:** Findings are confirmed for this checkout; production performance and configuration have not been independently measured.

## Executive summary

The overall licensing model is appropriate for an installable client that needs bounded offline operation: KernelBridge periodically verifies the installation, signs entitlement snapshots, and MediSphere evaluates those signed entitlements locally.

The main optimization opportunity is not to remove authorization checks. It is to avoid repeating the same local database reads and snapshot validation within one HTTP request. The current request path can verify license state, check its usability more than once, and re-evaluate module entitlements. Livewire requests repeat applicable middleware as separate HTTP requests.

Monthly usage limits are not general page-load checks. They run on selected record creation/completion operations; the usage report is an intentional exception that calculates counts across multiple record types.

The local probe also found two issues that should be treated separately from optimization:

1. MySQL was unavailable during the initial probe. After it was started, database-backed sessions/cache worked, but requests still showed meaningful local latency.
2. The homepage repeatedly returned HTTP 500 because the persisted KernelBridge deployment profile did not match the active configuration. Verification fails before its normal verification-interval shortcut. This was observed in the local checkout and is not proof of the production installation's state.

**Recommendation:** repair and verify the deployment profile first. Then add safe request-scoped reuse of license state and entitlement decisions, instrument the results, and preserve server-side checks on every protected operation. Do not use a cross-request cached boolean as proof that a license remains valid.

## First implementation step: opt-in request instrumentation

The first rollout step is metadata-only tracing; it does not change license or module decisions. It is implemented in this checkout and disabled by default. Set `PERFORMANCE_REQUEST_TRACE_ENABLED=true` temporarily in a client test deployment, then restart/reload the application using that deployment's normal configuration process. If configuration is cached, rebuild or clear that cache using the deployment's normal procedure. Inspect `storage/logs/laravel.log` for `medisphere.performance.request` entries.

Each entry includes the route name (not the URL or route parameters), method, response status, application middleware-pipeline time, database query count/time/slow-query count, counts of license-state and deployment-profile queries, licensing/module middleware time, module and limit decision counts, and matching KernelBridge verification HTTP attempts/statuses/failures/time. It also includes the ten query families with the highest cumulative database time; each family contains only the SQL operation, table names, an app-keyed HMAC fingerprint of the normalized query shape, query count, cumulative time, and maximum time. It deliberately omits SQL text, bindings, request paths, user identifiers, license payloads, and credentials. Pipeline time begins at the first middleware and excludes PHP/Laravel bootstrap, network transit, static assets, and browser rendering. Tracing writes one info-level log entry per handled request while enabled; disable it after collecting a short representative sample.

This trace provides a baseline for Phase 1 below. It does not measure browser rendering or static asset delivery, and the verification HTTP counters cover requests to the configured KernelBridge host ending in `/licenses/verify` or `/installations/verify`.

**Local smoke check:** with tracing enabled at process start, a local `GET /login` returned HTTP 200. Its trace recorded 488.86 ms in the application pipeline, five database queries totaling 150.36 ms, and no licensing verification HTTP request. The external request took about 3.5 seconds on this first local-server request. This is a wiring check and one local sample, not a client or production performance baseline.

**Client trial:** collect a short sample from a login, dashboard, one mapped module page, one Livewire update, and (in a controlled test deployment) a request when verification is due. Include the matching trace entries and approximate browser-visible times when reporting results. Turn tracing off after collection; it logs one info entry per handled request.

### Client sample received and first optimization

A client sent these local traces on 20 December 2026:

- `dashboard`: 28,570 ms application pipeline, 13,494 database queries totaling 10,203 ms, 8,896 license-state reads, 2,967 deployment-profile reads, 2,964 module-decision calls across 20 unique modules, and no remote verification request.
- `branding.logo`: 186 ms application pipeline, 25 database queries totaling 26 ms, 15 license-state reads, five deployment-profile reads, five module-decision calls for one unique module, and no remote verification request.

This confirms repeated **local** entitlement/license-state work, not a slow KernelBridge call, as a major contributor in these samples. The middleware timing values in these original records include downstream request processing and are not exclusive middleware costs; the implementation has since been corrected to stop timing before calling the next middleware. Cumulative database time is about 10.2 seconds of the 28.6-second dashboard pipeline; the rest still needs profiling.

The first optimization is now implemented: `ProductEntitlementService` is request-scoped and memoizes each module decision by module key for the current request. License-state or deployment-profile saves/deletes clear the memoized decisions. New HTTP requests, including Livewire requests, receive fresh service state. The trace now distinguishes module-decision invocations, actual evaluations, and cache hits.

The client needs to deploy this change before comparing traces. Expected evidence is a large reduction in license-state/profile query counts on repeated module checks, with the same route outcomes and a fresh evaluation on the next request. Do not infer the final latency improvement until measured. If total dashboard time remains high, investigate the remaining database queries and rendering costs separately.

### Additional pre-optimization sample: user administration and due verification

A trace at 11:32 on 20 December 2026 recorded `admin.users.index` at 11,908.8 ms, with 4,534 database queries totaling 2,893.3 ms, 2,985 license-state reads, 995 deployment-profile reads, and 993 module-decision calls across 20 unique modules. It also recorded one successful KernelBridge verification request taking 1,841.66 ms. The subsequent `branding.logo` trace had 25 database queries, 15 license-state reads, and five profile reads.

This record predates the 12:06 follow-up sample and lacks the newer evaluation/cache-hit fields, so it is a useful pre-optimization route sample, not evidence that the new memoization failed. It shows the same repeated local module-check pattern on the user-administration page. The single successful verification call is a separate, synchronous cost: it may occur when verification becomes due under the 15-minute interval. It should not be confused with the hundreds of repeated local module evaluations.

After updating the client, capture `admin.users.index` again both when verification is not due and, in a controlled test, when it is due. Expect one verification HTTP attempt only in the due case, and request-local module evaluations near the number of unique modules, with the rest recorded as cache hits. The old middleware timing fields in this record included downstream response work and should not be used to attribute time to either middleware.

### Client follow-up after request-scoped memoization

A follow-up sample received on 20 December 2026 shows the expected reduction. The original and follow-up are individual requests from the same client, not repeated-run percentiles or a controlled load test.

| Route / metric | Before | After | Change |
|---|---:|---:|---:|
| `dashboard` application pipeline | 28,570.32 ms | 2,277.03 ms | -92.0% |
| `dashboard` database queries | 13,494 | 1,718 | -87.3% |
| `dashboard` cumulative database time | 10,203.18 ms | 1,030.83 ms | -89.9% |
| `dashboard` license-state reads | 8,896 | 64 | -99.3% |
| `dashboard` deployment-profile reads | 2,967 | 23 | -99.2% |
| `dashboard` module decision evaluations | Not recorded | 20 | 20 unique decisions |
| `dashboard` module decision cache hits | Not recorded | 2,944 | 2,944 reused decisions |
| `branding.logo` database queries | 25 | 9 | -64.0% |
| `branding.logo` cumulative database time | 26.06 ms | 17.26 ms | -33.8% |

Both post-change routes returned HTTP 200, and neither made a remote verification request. The new middleware timings are now exclusive: the dashboard reported 33.39 ms in central-license middleware and 1.86 ms in module middleware. This supports the finding that local repeated entitlement work was the principal issue in the original dashboard sample.

The optimization delivered a large improvement, but the dashboard still executes 1,718 database queries and spends about 1.03 seconds in database calls. The next step is to identify the remaining query-heavy dashboard/rendering paths without logging raw SQL, bindings, patient data, or other sensitive values. Capture several warmed dashboard samples and representative Livewire updates, then add temporary safe query fingerprints or targeted query-family counters in a controlled environment. Set targets from repeated measurements rather than treating this pair of samples as a production SLO.

### Post-optimization user creation page sample

A trace at 12:24 on 20 December 2026 recorded `admin.users.create` at 2,693.02 ms, with 913 database queries totaling 586.97 ms, 63 license-state reads, and 23 deployment-profile reads. Of 1,526 module-decision calls, 20 were evaluations and 1,506 were request-local cache hits; there was no remote verification request. This is consistent with the dashboard improvement: repeated local module calls are being memoized, while database activity outside those decisions remains.

The route differs from the earlier `admin.users.index` sample, so its latency is not a direct before/after comparison. The new `branding.logo` sample returned 200 in 169.56 ms with nine database queries totaling 14.77 ms, three license-state reads, and one profile read. Both observations are single requests; use repeated warmed samples before drawing conclusions about typical latency.

A follow-up `branding.logo` trace at 19:03 on 20 December recorded HTTP 200 in 332.98 ms, with nine database queries totaling 23.20 ms and no query exceeding the configured slow-query threshold. It retained three license-state reads and one deployment-profile read, with one module-decision evaluation and four cache hits. The exclusive central-license and installation-module middleware timings were 0.05 ms and 5.59 ms, respectively, and no remote verification request occurred. The query families were session reads/updates and license/profile lookups; the trace contained no `modules` query family.

A repeated follow-up at 19:09 recorded HTTP 200 in 381.83 ms, with nine database queries totaling 26.87 ms and no slow queries. It matched the earlier result: three license-state reads, one profile read, one module-decision evaluation, four cache hits, 0.08 ms central-license middleware, 7.18 ms installation-module middleware, and no remote verification. The result confirms consistency for this low-cost route, not a representative value for dashboard or user-administration latency.

The remaining 913 database queries on the user-creation page warrant investigation. That sample predates query-family aggregation, so it does not identify their source. Query-family aggregation is now implemented in the opt-in request trace. After deploying this version, capture `admin.users.create` again and compare the highest cumulative-time families; do not log raw SQL, bindings, form values, or user data.

### Remaining module query family and sidebar fix

A later `admin.users.create` trace at 12:32 on 20 December recorded 1,450.53 ms application-pipeline time and 913 database queries / 612.07 ms cumulative database time. The largest query family was `SELECT` from `modules`: 798 calls and 500.89 ms total. Licensing middleware accounted for only 15.70 ms and installation-module middleware 0.69 ms; 20 of 1,526 module-decision calls were evaluations and 1,506 were request-local cache hits. There was no remote verification request.

The matching application path is sidebar rendering under strict entitlement enforcement: each menu item checks the user's assigned permissions, and `ProductEntitlementService::permissionModule()` resolves each permission's `module_id`. The sidebar already eager-loaded role permissions, but not their related entitlement module, so permission checks could repeat module lookups across menu items. `Permission` also has a legacy string attribute named `module`, so the eager-loaded Eloquent relation uses the non-conflicting `entitlementModule` name.

The fix now eager-loads `roles.permissions.entitlementModule` and `temporaryPermissions.permission.entitlementModule` when building the sidebar, and the entitlement service consumes that relation. A focused regression test exercises strict permission checks across multiple sidebar modules and asserts that module-table reads stay bounded. It preserves per-request entitlement decisions and the existing permission checks; it does not cache authorization between requests.

The client trace does not include whether strict enforcement was enabled, so this code-path attribution is strongest when it is. Deploy the fix, then capture several warmed `admin.users.create` traces with `database_top_query_families`, evaluation/cache-hit counters, and route status. If the `modules` family remains high, report the deployment's strict-enforcement setting as a boolean and the new query-family counts; do not include environment secrets or raw SQL.

## Performance Intelligence: sampled route analysis

The application now persists sampled request metadata and provides an Artisan report, reusing the existing `TraceRequestPerformance` middleware and `RequestPerformanceTrace` service. This is disabled by default. It records only named route, method, status, duration, optional database counts/times and query-family fingerprints, logical group, Livewire flag/hydration count, sample probability, middleware timings, and timestamp. It does not record URL/path parameters, request/response bodies, patient/user identifiers, session IDs, SQL text/bindings, component names, or licensing payloads.

### Installation and configuration

1. Deploy the migration and code, then run `php artisan migrate --force`.
2. Set `PERFORMANCE_REQUEST_TRACE_ENABLED=true` and choose a sampling rate, for example `PERFORMANCE_TRACE_SAMPLE_RATE=0.10`. Sampling rate is clamped to 0–1 and stored at four-decimal precision. A 0.10 rate means each eligible request has a 10% inclusion probability.
3. Keep `PERFORMANCE_TRACE_EXCLUDE_SENSITIVE=true`. If it is false, telemetry collection fails closed and records nothing; sensitive fields are never collected by this feature.
4. Configure retention and collection switches as appropriate. If the deployment uses cached configuration, run `php artisan config:clear` and rebuild it with `php artisan config:cache` after changing these settings. Group aliases also have a code-level fallback so an older cache does not reject supported groups.
5. Ensure Laravel's scheduler runs (`php artisan schedule:run` from the normal once-per-minute scheduler). `performance:prune` runs daily and removes samples older than the configured retention.
6. Disable tracing after collecting enough data; historical samples remain available until retention cleanup.

Supported settings (also listed in `.env.example`):

| Environment variable | Default | Behavior |
|---|---:|---|
| `PERFORMANCE_REQUEST_TRACE_ENABLED` | `false` | Enables request sampling and metadata logging/persistence. |
| `PERFORMANCE_TRACE_SAMPLE_RATE` | `0.10` | Inclusion probability from 0 to 1. |
| `PERFORMANCE_TRACE_RETENTION_DAYS` | `7` | Retention window, minimum one day. |
| `PERFORMANCE_TRACE_INCLUDE_DATABASE` | `true` | Collects query count/time and the top query-family fingerprints. When false, database metrics are null/not collected. |
| `PERFORMANCE_TRACE_INCLUDE_LIVEWIRE` | `true` | Includes Livewire update requests. When false, they are not sampled. |
| `PERFORMANCE_TRACE_EXCLUDE_SENSITIVE` | `true` | Required privacy guard. False disables collection. |

### Commands

```text
php artisan performance:report
php artisan performance:report --period=24h
php artisan performance:report --group=pharmacy
php artisan performance:report --sort=p95
php artisan performance:report --sort=total-time
php artisan performance:report --outliers=10
php artisan performance:prune
```

`--period` accepts a positive integer followed by `m`, `h`, or `d` (maximum 365 days); the default is `24h`. Reports can only analyze retained rows. `--group` accepts the group key or label: `core-dashboard`, `patients`, `pharmacy`, `clinic`, `laboratory`, `billing`, `administration`, or `livewire`. `--sort` chooses which ranking is shown first; all five rankings are still printed. `--outliers` controls how many routes appear in each ranking (1–100).

Route groups are inferred from stable route-name segments, not URL paths. Livewire update requests are grouped under `Livewire` and the stored route is the Livewire update route; full-page Livewire component routes are also detected from the route action, but the component class name is never stored. This deliberately avoids using Referer, page paths, component names, or Livewire payloads to infer the originating page. A Livewire update's parent-page attribution is therefore not available.

The report shows observed sample count separately from estimated request count. Estimated request volume and totals use each record's inverse sampling probability (`1 / sample_rate`); latency average, p50, and p95 use weighted observations. The estimates are approximate, especially for routes with few samples or a changing traffic mix. Routes below five observed samples are explicitly flagged and their percentile rankings should be treated as directional.

Rankings include p95 latency, estimated cumulative request-processing time, estimated database execution time, estimated database query count, and slowest Livewire updates. Query families use operation/table labels and app-keyed HMAC fingerprints only. Signals are heuristics: repeated SELECT families (10+ on average per request) are flagged as possible N+1 patterns; repeated lower-count families, query families with high cumulative/max time, middleware averaging at least 50 ms, measured licensing middleware overhead, routes with high volume and latency, and Livewire updates with multiple component hydrations/high latency are also called out. These do not prove an N+1 or identify a specific SQL statement; inspect the route and query plans before changing code.

Request duration includes Laravel application work through response handling, including server-side controller and view/Livewire rendering. It excludes PHP bootstrap, network transfer, asset loading, and browser paint/LCP. Browser-visible rendering still needs client-side measurements; this report distinguishes server-side route bottlenecks but cannot diagnose slow CSS/JavaScript or client rendering.

Monitoring writes occur after the measured sample is assembled, so the sample's own database insert is excluded from its query count/time and measured duration. Persistence/logging errors are isolated from application requests and emit a metadata-only warning where possible. If the report says the sample table is missing, run migrations; if it is empty, check the trace enable flag, exclusion guard, sample rate, Livewire/database switches, and that eligible requests occurred in the selected retained period.

### Implementation stages and validation

1. **Configuration and privacy-safe storage:** sampling, collection switches, indexed retention schema, and route grouping; verified by migration execution under SQLite, config/sampling, privacy, and group-classification tests.
2. **Collection and isolation:** existing trace extended for metadata persistence and Livewire hydration counts; verified by Livewire update/full-page detection and persistence-failure-isolation tests, plus the existing trace tests.
3. **Analysis and commands:** weighted route/group aggregates, percentiles, rankings, signals, and pruning; verified by weighting, empty/insufficient data, recommendation, option-validation, and retention tests.
4. **Overall verification:** focused performance-intelligence, existing trace, and role/module suites passed: 27 tests / 127 assertions. The complete `CentralLicensingTest` run had 48 passes and one previously observed unrelated activation breadcrumb glyph assertion failure. Pint and whitespace checks passed; migration SQL was also verified with `--pretend`.

## Findings

### 1. License verification is invoked on eligible requests

`bootstrap/app.php` attaches `EnsureCentralLicense` and `EnsureInstallationModules` to the route collection. `EnsureCentralLicense` exempts licensing, login/logout, password recovery, health, installation setup, and branding paths; other routes, including `/`, reach license verification. The licensing provider also registers the middleware for Livewire's persistent middleware.

The middleware calls `LicenseVerificationService::verify()` and then checks `hasUsableLicense()`. The service is designed to avoid a remote verification when the last successful verification is still within the configured interval (15 minutes in this checkout) and the cached license remains usable. Therefore:

- The application invokes the verification path on eligible requests.
- A healthy, recently verified license should not cause a KernelBridge HTTP request on every page load.
- A request that crosses the verification interval may perform synchronous remote verification, subject to the configured connection/request timeouts.
- A mismatch or other failure before the interval shortcut can recur on each request.

The installed KernelBridge package also schedules a forced verification job at the configured interval. Whether this job is active depends on deployment scheduler configuration. The scheduler and an interactive request reaching the verification boundary should be checked for possible overlapping remote verification.

Relevant code: [bootstrap/app.php](../bootstrap/app.php), [EnsureCentralLicense.php](../app/Http/Middleware/EnsureCentralLicense.php), [LicenseVerificationService.php](../vendor/kernelbridge/licensing-client-laravel/src/Services/LicenseVerificationService.php), and [KernelBridgeLicensingServiceProvider.php](../vendor/kernelbridge/licensing-client-laravel/src/KernelBridgeLicensingServiceProvider.php).

### 2. Local license-state validation repeats database work

`LicenseCacheService::state()` uses `firstOrCreate` against the local license-state table. `hasUsableLicense()` checks deployment-profile readiness, loads state, and validates status, expiry/offline grace, configuration fingerprint, signature, and installation binding. `entitlementDecision()` loads state and calls `hasUsableLicense()` as part of its decision.

Consequently, before the first optimization, a request entering both license middleware and module-mapped routes could reload and revalidate the same local state multiple times. The current checkout now memoizes module decisions per request; repeated profile/state checks that happen outside those module decisions may still remain. `SidebarService` also has per-instance caches while rendering a sidebar, but these do not share results with middleware or other service instances.

This work is local database and validation work, not necessarily a remote licensing API call. It can still add latency, particularly when the database is slow.

Relevant code: [LicenseCacheService.php](../vendor/kernelbridge/licensing-client-laravel/src/Services/LicenseCacheService.php), [ProductEntitlementService.php](../app/Services/ProductEntitlementService.php), [CentralLicenseService.php](../app/Services/CentralLicenseService.php), and [SidebarService.php](../app/Services/SidebarService.php).

### 3. Module checks run for mapped routes, not just for navigation

`EnsureInstallationModules` runs on every route, but performs an entitlement check only when the route name or sync path matches a rule in `config/installation_routes.php`. That configuration maps many clinical, pharmacy, finance, administration, reporting, and partner routes to one or more module grants.

This is the right enforcement layer: a hidden navigation item must not be the only thing stopping direct access. The optimization target is repeated evaluation of a grant within the same request, not removal of server-side route enforcement. Livewire requests also need the relevant original-route checks reapplied.

Relevant code: [EnsureInstallationModules.php](../app/Http/Middleware/EnsureInstallationModules.php), [installation_routes.php](../config/installation_routes.php), [AppServiceProvider.php](../app/Providers/AppServiceProvider.php), and [CentralLicensingServiceProvider.php](../app/Providers/CentralLicensingServiceProvider.php).

### 4. Usage limits are primarily write-path checks

`EnforcesMonthlyUsageLimit` invokes `MonthlyRecordLimit` for selected model inserts and, for completed payments, a qualifying status update. When a finite grant applies, enforcement takes a quota lock and counts usage in the current period. The user-account limit is invoked when an active user is added or reactivated.

These are not checks on every ordinary page render. The plan-usage screen is different: `monthlyUsage()` calculates counts for eight usage categories and resolves their grants. If that screen or record-creation operations are slow, measure their counts, locks, and database query plans independently.

Relevant code: [EnforcesMonthlyUsageLimit.php](../app/Models/Traits/EnforcesMonthlyUsageLimit.php), [MonthlyRecordLimit.php](../app/Services/MonthlyRecordLimit.php), [PlanUsageController.php](../app/Http/Controllers/Admin/PlanUsageController.php), and [UserAccountLimit.php](../app/Services/UserAccountLimit.php).

### 5. Local runtime observations

The probe used this checkout with `php artisan serve` on `127.0.0.1:8000`; it was not a production or load test. Laravel reported `APP_ENV=local`, debug enabled, database-backed sessions/cache, and uncached config/routes. The first probe was affected by MySQL being stopped.

After MySQL was started and warm requests were repeated:

| Request | Result | Observed time |
|---|---:|---:|
| `/up` | 200 | about 1.3 s |
| `/login` | 200 | about 0.9 s |
| `/` | 500 | about 2.2–4.0 s |

The root-page exception identified a deployment-profile mismatch: the persisted profile did not match active licensing configuration. `/login` is exempt from central license verification, which is consistent with the differing outcomes. A slow-query warning in the local log recorded a MySQL query at approximately 3.1 seconds; the configured logging threshold defaults to 1 second.

These few local requests do not establish production p50/p95 latency, the active production license state, or whether the slow query was caused by licensing. Resolve the profile issue and collect request-correlated production-like measurements before attributing all slowness to licensing.

## Recommended target behavior

For each protected HTTP request:

1. Resolve the installation's deployment profile and license state once where practical.
2. Perform required local validity checks: signed snapshot integrity, expiry/offline grace, configuration/installation binding, and license status.
3. Perform remote verification only when due or explicitly requested, retaining the existing bounded outage/grace policy.
4. Evaluate each unique required module/limit grant once for that request and reuse the decision in middleware, page rendering, and Livewire hydration/update processing.
5. Apply user, role, permission, tenant, department, and resource authorization as before.
6. Discard request-local decisions at the end of the HTTP request. A later request, including a Livewire request, starts fresh.

Usage limits remain enforced at the relevant write boundary, with their transactional/locking behavior preserved.

## Implementation guide

### Phase 0 — Restore a valid baseline

- Compare the active, non-secret deployment settings with the persisted deployment profile. Never include API tokens, signing keys, license credentials, or signed payloads in logs or this report.
- Back up the licensing/profile data before any repair.
- Use the supported provisioning/recovery procedure only after confirming the intended mode, API endpoint, product identity, and credential/signing-key configuration. Do not blindly reinitialize a profile; it may replace the existing trust/configuration record.
- Confirm `/`, `/login`, `/up`, and one authenticated module route return expected status codes. Confirm that the profile-mismatch exception no longer appears.
- Verify the scheduler/queue deployment separately; do not assume the package's scheduled forced verification is running.

**Exit criteria:** the local and target deployment profile checks pass; ordinary eligible routes no longer fail with a profile mismatch; remote verification behavior is observable.

### Phase 1 — Establish request-level measurements

- Add or enable request-correlated timing for `EnsureCentralLicense`, module entitlement evaluation, and total application response time.
- Record only safe metadata: route name, duration, count of local license-state reads, count of unique module/limit decisions, whether remote verification was attempted, and outcome category. Do not log grant payloads, credentials, patient information, SQL bindings, or signed license data.
- Measure representative routes: login, dashboard, one route per major module, the usage report, and one quota-enforced write. Include normal page renders and Livewire updates.
- Compare warm requests, a request when verification is due, and behavior during a controlled licensing-service outage in a non-production environment.
- Correlate application timings with the existing slow-query logs and actual database query plans.

**Exit criteria:** identify how many state/profile reads and entitlement decisions occur per request, how often remote calls occur, and which route/query contributes most to latency.

### Phase 2 — Add request-scoped reuse (module-decision slice implemented)

The first slice is implemented in the application adapter. `ProductEntitlementService` is a Laravel scoped service and memoizes resolved module decisions by module key. License-state and deployment-profile saves/deletes flush that memo. Request-trace metrics report decision invocations, evaluations, and cache hits.

- Use Laravel's request-scoped lifecycle, not a process-wide singleton or persistent shared cache. Confirm that long-running workers reset the context between requests.
- The implemented cache memoizes module decisions by stable module key, using the existing package grant and signature-validation code. It does not duplicate signature validation or cache raw license validity.
- License-state and deployment-profile model saves/deletes invalidate cached module decisions, including refresh, activation, rejection, and deactivation paths that persist state.
- Reuse license-state/usability and deployment-profile validation within one request only if subsequent client measurements show these uncached reads remain material. Prefer a supported package extension or adapter that does not shadow signed snapshot validation.
- Keep time-sensitive validity rules correct at request start and avoid extending expiry/offline grace through memoization.
- Ensure Livewire's subsequent HTTP requests perform fresh checks while reusing decisions within each individual update request.
- Prefer upstream package changes over editing `vendor/` files. The package currently exposes state/grant helpers that issue their own state reads; app-only memoization may reduce duplicate module decisions without removing all package-internal reads. Measure both before and after.

**Do not** cache an `is_licensed=true` result across requests or rely on sidebar visibility as authorization.

### Phase 3 — Optimize only measured quota/storage bottlenecks

- If quota-enforced writes are slow, capture query plans for the period counts and review existing indexes on date/status/filter columns. Add indexes only after confirming the deployed schema and measuring write/storage impact.
- Preserve the quota lock and transaction semantics while changing count logic; concurrent writes must not exceed the plan limit.
- Treat the usage report's eight category counts as an independent page optimization. Consider combining compatible aggregates only if semantics and query plans support it.
- If database-backed session/cache activity is a material contributor, evaluate Redis or another supported shared driver with deployment owners. Verify availability, persistence, security, and failure behavior before changing production drivers.

## Validation and acceptance criteria

The implementation is ready for rollout only when tests and non-production measurements demonstrate all of the following:

- Invalid, expired, revoked, stale, or configuration-mismatched licenses remain denied; no optimization turns failures into an allowed/default plan.
- Valid requests preserve current module, role, permission, and user-module behavior.
- Each unique entitlement decision is evaluated no more than once per HTTP request where the request context applies.
- A new HTTP request—including every Livewire update—starts with fresh request-local decisions.
- Activation, refresh, forced verification, rejection, and deactivation cannot leave stale request-local state in use.
- Remote verification remains bounded by the configured interval except for explicit forced/manual checks, with the outage/offline-grace policy unchanged.
- Quota-enforced inserts and completion transitions retain correct concurrent-limit behavior.
- Query count, database time, and end-to-end p50/p95 latency improve on a representative non-production dataset. Record before/after values and test route/status parity.

Roll out behind a reversible change where practical. Monitor license-denial reasons, verification failures, slow queries, response latency, and quota-validation errors after deployment. Roll back the optimization if authorization outcomes differ or checks become stale across requests.

## Non-goals and cautions

- Do not remove server-side license/module enforcement to improve response time.
- Do not perform a remote licensing call on every page request.
- Do not cache authorization booleans across requests without a separately designed expiry, revocation, invalidation, and tenant/installation-isolation policy.
- Do not optimize monthly limits as if they were global page middleware.
- Do not infer production latency from `php artisan serve`, `/up`, or the small local sample above.
- Do not edit the installed `vendor/` package directly; use a reviewed upstream/package release or a supported application adapter.

## Evidence references

- Route-wide middleware attachment: [bootstrap/app.php](../bootstrap/app.php)
- License and module middleware: [EnsureCentralLicense.php](../app/Http/Middleware/EnsureCentralLicense.php), [EnsureInstallationModules.php](../app/Http/Middleware/EnsureInstallationModules.php)
- Request-persistent middleware registration: [CentralLicensingServiceProvider.php](../app/Providers/CentralLicensingServiceProvider.php), [AppServiceProvider.php](../app/Providers/AppServiceProvider.php)
- Module route mapping and entitlement adapter: [installation_routes.php](../config/installation_routes.php), [ProductEntitlementService.php](../app/Services/ProductEntitlementService.php), [CentralLicenseService.php](../app/Services/CentralLicenseService.php)
- SDK verification and local state: [LicenseVerificationService.php](../vendor/kernelbridge/licensing-client-laravel/src/Services/LicenseVerificationService.php), [LicenseCacheService.php](../vendor/kernelbridge/licensing-client-laravel/src/Services/LicenseCacheService.php)
- Usage boundaries: [EnforcesMonthlyUsageLimit.php](../app/Models/Traits/EnforcesMonthlyUsageLimit.php), [MonthlyRecordLimit.php](../app/Services/MonthlyRecordLimit.php), [UserAccountLimit.php](../app/Services/UserAccountLimit.php)
- Query-time threshold: [performance.php](../config/performance.php), [AppServiceProvider.php](../app/Providers/AppServiceProvider.php)
