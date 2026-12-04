# Server update guide

The System Update page compares the installed `main` branch with `origin/main`. It clearly reports when an update is available, when the installation is up to date, or why an update cannot start. An update is offered only for a clean, fast-forwardable checkout of the expected MediSphere Server repository.

The updater enables maintenance mode, fast-forwards the code, installs dependencies from `composer.lock`, runs migrations, then executes the release actions below. It clears Laravel optimization caches and restores the application afterward.

## Current release: Plan Usage

Administrators can open **System → Plan Usage** or visit `/admin/system/usage` to view this organization’s current calendar-month quotas. The chart compares usage with the published limit for regular and walk-in patient registrations, pharmacy dispense transactions, bills, completed payments, investigation requests, patient visits, and admissions. Counts use the quota’s configured time zone and the same cancellation/completion rules as enforcement; the page displays aggregate counts only.

This release’s manifest runs `Database\Seeders\SystemUpdateSeeder` and `Database\Seeders\PlanUsageSeeder` after migrations so existing installations receive the administrator sidebar entries.

## Release-specific actions

Keep `deploy/update-manifest.json` in sync with this guide for every release:

- Add each required Artisan command to `artisan_commands` in execution order.
- Add each required seeder class to `seeders` in execution order.
- Use exact command names, arguments as separate strings, and fully qualified `Database\Seeders\...` class names.
- The updater executes every listed action automatically as the authenticated application administrator. Only include reviewed, production-safe, repeatable actions.
- Do not put shell scripts, credentials, or secrets in the manifest or this guide.

Example:

```json
{
  "artisan_commands": [
    {
      "command": "catalogue:publish",
      "arguments": ["--product=MEDISPHERE"]
    }
  ],
  "seeders": ["Database\\Seeders\\ModulePermissionSeeder"]
}
```

If a release needs no additional work, leave both arrays empty.
