<?php

namespace Tests\Feature;

use App\Livewire\Reports\MyActivityReport;
use App\Models\User;
use App\Services\LicenseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MyActivityReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('visit_activities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('recorded_by');
            $table->text('activity');
            $table->timestamps();
        });

        Schema::create('patient_visits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });

        $this->mock(LicenseService::class, function ($mock): void {
            $mock->shouldReceive('reportTableEnabled')->andReturn(true);
        });
    }

    public function test_my_activity_page_paginates_in_the_database_and_uses_modern_styles(): void
    {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Report User',
            'email' => 'report@example.test',
            'password' => 'password',
        ]));
        $this->actingAs($user);

        foreach (range(0, 19) as $minute) {
            DB::table('visit_activities')->insert([
                'recorded_by' => $user->id,
                'activity' => 'Activity '.$minute,
                'created_at' => now()->subMinutes($minute),
                'updated_at' => now()->subMinutes($minute),
            ]);
            DB::table('patient_visits')->insert([
                'created_by' => $user->id,
                'created_at' => now()->subMinutes($minute),
                'updated_at' => now()->subMinutes($minute),
            ]);
        }

        $component = new MyActivityReport();
        $component->dateFrom = today()->format('Y-m-d');
        $component->dateTo = today()->format('Y-m-d');
        $view = $component->render();
        $view->with([
            'activityType' => $component->activityType,
            'chartType' => $component->chartType,
            'dateFrom' => $component->dateFrom,
            'dateTo' => $component->dateTo,
            'todayOnly' => $component->todayOnly,
        ]);
        $activities = $view->getData()['activities'];
        $html = $view->render();

        $this->assertSame(40, $view->getData()['summary']['total']);
        $this->assertSame(2, $view->getData()['summary']['activity_types']);
        $this->assertSame(15, $activities->count());
        $this->assertSame(40, $activities->total());
        $this->assertStringContainsString('text-3xl font-semibold leading-tight text-med-ink', $html);
        $this->assertStringNotContainsString('d-flex', $html);
    }
}
