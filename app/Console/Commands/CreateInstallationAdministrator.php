<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateInstallationAdministrator extends Command
{
    protected $signature = 'installation:admin-create';

    protected $description = 'Create the first installation administrator using interactive prompts';

    public function handle(): int
    {
        if (User::withTrashed()->where('is_installation_admin', true)->exists()) {
            $this->error('An installation administrator already exists. This command will not replace or reset that account.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Administrator name'));
        $email = strtolower(trim((string) $this->ask('Administrator email')));
        $password = (string) $this->secret('Password (at least 12 characters)');
        $passwordConfirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('That email already belongs to a local account. This command will not promote or overwrite an existing account.');

            return self::FAILURE;
        }

        $result = app(\App\Services\UserAccountLimit::class)->withSeatLock(fn (): string => DB::transaction(function () use ($name, $email, $password): string {
            if (User::withTrashed()->where('is_installation_admin', true)->lockForUpdate()->exists()) {
                return 'administrator_exists';
            }

            if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                return 'email_exists';
            }

            $role = Role::withoutEvents(fn (): Role => Role::firstOrCreate(
                ['name' => 'administrator'],
                ['display_name' => 'Administrator'],
            ));

            app(\App\Services\UserAccountLimit::class)->assertCanAddActiveUser();
            $admin = new User;
            $admin->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'is_installation_admin' => true,
            ]);
            $admin->saveQuietly();
            $admin->assignRole($role);

            return 'created';
        }));

        if ($result === 'administrator_exists') {
            $this->error('An installation administrator already exists. This command will not replace or reset that account.');

            return self::FAILURE;
        }
        if ($result === 'email_exists') {
            $this->error('That email already belongs to a local account. This command will not promote or overwrite an existing account.');

            return self::FAILURE;
        }

        $this->info('Installation administrator created. Sign in with the email you entered; the password was not displayed or stored in command output.');

        return self::SUCCESS;
    }
}
