# Server update guide

The System Update page compares the installed `main` branch with `origin/main`. An update is offered only for a clean, fast-forwardable checkout of the expected MediSphere Server repository.

The updater enables maintenance mode, fast-forwards the code, installs dependencies from `composer.lock`, runs migrations, then executes the release actions below. It clears Laravel optimization caches and restores the application afterward.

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
