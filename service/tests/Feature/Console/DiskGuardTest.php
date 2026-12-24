<?php

namespace Tests\Feature\Console;

use App\Services\Ops\DiskUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Mockery\MockInterface;
use Tests\TestCase;

class DiskGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $statePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->statePath = storage_path('framework/testing/disk-guard.json');
        File::delete($this->statePath);

        config([
            'deployment.disk_guard.enabled' => true,
            'deployment.disk_guard.path' => '/',
            'deployment.disk_guard.threshold_percent' => 75.0,
            'deployment.disk_guard.emergency_percent' => 90.0,
            'deployment.disk_guard.min_interval_minutes' => 0,
            'deployment.disk_guard.timeout_seconds' => 60,
            'deployment.disk_guard.janitor_binary' => PHP_BINARY,
            'deployment.disk_guard.janitor_workspace' => base_path(),
            'deployment.disk_guard.janitor_policy' => '',
            'deployment.disk_guard.state_path' => $this->statePath,
        ]);

        Process::fake();
    }

    protected function tearDown(): void
    {
        File::delete($this->statePath);
        parent::tearDown();
    }

    public function test_does_nothing_below_the_threshold(): void
    {
        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->once()->andReturn(40.0);
        });

        $this->artisan('disk:guard')
            ->expectsOutputToContain('below the threshold')
            ->assertSuccessful();

        Process::assertNothingRan();
        $this->assertDatabaseMissing('audit_log_entries', ['action' => 'disk.guard_run']);
    }

    public function test_does_nothing_when_disabled(): void
    {
        config(['deployment.disk_guard.enabled' => false]);

        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('percent');
        });

        $this->artisan('disk:guard')->assertSuccessful();

        Process::assertNothingRan();
    }

    public function test_runs_the_janitor_with_deletions_enabled_above_the_threshold(): void
    {
        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->twice()->andReturn(90.0, 70.0);
        });

        $this->artisan('disk:guard')
            ->expectsOutputToContain('Disk janitor completed')
            ->assertSuccessful();

        Process::assertRan(function ($process): bool {
            return in_array('disk.clean', $process->command, true)
                && in_array('--target=server-disk-janitor', $process->command, true)
                && in_array('--payload={"dry_run":false,"pressure":true}', $process->command, true);
        });

        $this->assertFileExists($this->statePath);
        $this->assertDatabaseHas('audit_log_entries', ['action' => 'disk.guard_run']);
    }

    public function test_dry_run_never_marks_a_destructive_run(): void
    {
        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->twice()->andReturn(90.0, 85.0);
        });

        $this->artisan('disk:guard', ['--dry-run' => true])->assertSuccessful();

        Process::assertRan(function ($process): bool {
            return in_array('--payload={"dry_run":true,"pressure":true}', $process->command, true);
        });

        $this->assertFileDoesNotExist($this->statePath);
    }

    public function test_reports_a_failing_janitor(): void
    {
        Process::fake(fn () => Process::result('', 'blocked', 2));

        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->twice()->andReturn(95.0, 94.0);
        });

        $this->artisan('disk:guard')->assertFailed();

        $this->assertDatabaseHas('audit_log_entries', ['action' => 'disk.guard_run']);
    }

    public function test_reports_a_missing_janitor(): void
    {
        config(['deployment.disk_guard.janitor_binary' => '/nonexistent/agent']);

        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->once()->andReturn(95.0);
        });

        $this->artisan('disk:guard')
            ->expectsOutputToContain('not available')
            ->assertFailed();

        Process::assertNothingRan();
    }

    public function test_scheduled_mode_runs_below_threshold_without_pressure_and_passes_retention_overrides(): void
    {
        config([
            'deployment.disk_guard.retention_overrides' => [
                'deploy-backups' => ['keep_newest' => 2],
            ],
        ]);

        $this->mock(DiskUsage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('percent')->twice()->andReturn(45.0, 42.0);
        });

        $this->artisan('disk:guard', ['--scheduled' => true])
            ->expectsOutputToContain('Disk janitor completed')
            ->assertSuccessful();

        Process::assertRan(function ($process): bool {
            return in_array('--payload={"dry_run":false,"retention_overrides":{"deploy-backups":{"keep_newest":2}}}', $process->command, true);
        });
    }
}
