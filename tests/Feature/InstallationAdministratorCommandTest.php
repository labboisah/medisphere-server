<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InstallationAdministratorCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_installation_admin')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
        });
    }

    public function test_it_creates_the_first_installation_administrator_with_interactive_credentials(): void
    {
        $this->artisan('installation:admin-create')
            ->expectsQuestion('Administrator name', 'Clinic Owner')
            ->expectsQuestion('Administrator email', 'owner@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'clinic-owner-password')
            ->expectsQuestion('Confirm password', 'clinic-owner-password')
            ->expectsOutput('Installation administrator created. Sign in with the email you entered; the password was not displayed or stored in command output.')
            ->assertExitCode(0);

        $admin = User::query()->where('email', 'owner@example.test')->firstOrFail();

        $this->assertTrue($admin->is_installation_admin);
        $this->assertTrue(Hash::check('clinic-owner-password', $admin->password));
        $this->assertTrue($admin->hasRole('administrator'));
    }

    public function test_it_will_not_overwrite_an_existing_installation_administrator(): void
    {
        $existing = new User([
            'name' => 'Existing Owner',
            'email' => 'existing@example.test',
            'password' => 'existing-owner-password',
        ]);
        $existing->saveQuietly();
        $existing->forceFill(['is_installation_admin' => true])->saveQuietly();

        $this->artisan('installation:admin-create')
            ->expectsOutput('An installation administrator already exists. This command will not replace or reset that account.')
            ->assertExitCode(1);

        $this->assertSame(1, User::query()->where('is_installation_admin', true)->count());
    }
}
