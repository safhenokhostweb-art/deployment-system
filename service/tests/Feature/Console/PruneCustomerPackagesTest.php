<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use Tests\TestCase;

class PruneCustomerPackagesTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = str_replace('\\', '/', sys_get_temp_dir()) . '/prune_customer_packages_' . uniqid();
        @mkdir($this->tempDir . '/install-packages', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_command_keeps_newest_five_and_protects_active_package_from_saas_db(): void
    {
        $packagesDir = $this->tempDir . '/install-packages';
        $versions = ['1.1.10', '1.1.11', '1.1.12', '1.1.13', '1.1.14', '1.1.15', '1.1.16'];
        $files = [];
        foreach ($versions as $idx => $ver) {
            $path = $packagesDir . "/customer-site-v{$ver}.zip";
            file_put_contents($path, str_repeat('x', 128));
            // Deliberately invert mtime on oldest to verify semantic version ordering
            touch($path, time() - ($idx * 10));
            $files[$ver] = $path;
        }

        // Create a minimal SQLite DB simulating saas-platform's customer_installation_packages
        $sqlitePath = $this->tempDir . '/saas.sqlite';
        $pdo = new PDO('sqlite:' . $sqlitePath);
        $pdo->exec('CREATE TABLE customer_installation_packages (id INTEGER PRIMARY KEY, version TEXT, local_path TEXT, is_active INTEGER)');
        $stmt = $pdo->prepare('INSERT INTO customer_installation_packages (version, local_path, is_active) VALUES (?, ?, 1)');
        $stmt->execute(['1.1.10', $files['1.1.10']]);

        $saasEnvPath = $this->tempDir . '/saas.env';
        file_put_contents($saasEnvPath, "DB_CONNECTION=sqlite\nDB_DATABASE={$sqlitePath}\n");

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.customer_packages_glob' => $packagesDir . '/*.zip',
            'deployment.server_disk_agent.customer_packages_keep' => 5,
            'deployment.server_disk_agent.saas_platform_env_path' => $saasEnvPath,
        ]);

        $this->artisan('server-disk:prune-customer-packages --dry-run')
            ->expectsOutputToContain('dry run')
            ->assertSuccessful();

        $this->assertFileExists($files['1.1.11']);

        $this->artisan('server-disk:prune-customer-packages')
            ->expectsOutputToContain('pruned=1')
            ->assertSuccessful();

        // v1.1.11 was pruned; v1.1.10 (active in DB) and v1.1.12..v1.1.16 (newest 5) remain
        $this->assertFileDoesNotExist($files['1.1.11']);
        $this->assertFileExists($files['1.1.10']);
        foreach (['1.1.12', '1.1.13', '1.1.14', '1.1.15', '1.1.16'] as $keptVer) {
            $this->assertFileExists($files[$keptVer]);
        }

        $this->assertDatabaseHas('audit_log_entries', [
            'action' => 'server_disk_agent.customer_packages_pruned',
            'actor_identifier' => 'scheduler:server-disk:prune-customer-packages',
        ]);
    }

    public function test_command_is_registered_in_scheduler(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'server-disk:prune-customer-packages'));

        $this->assertCount(1, $events);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : @unlink($full);
        }
        @rmdir($dir);
    }
}
