<?php

namespace Tests\Feature\Api;

use App\Services\Ops\ServerDiskAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServerDiskAgentTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-server-disk-agent-secret-0123456789abcdef';
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'deployment.server_disk_agent.secret' => $this->secret,
        ]);

        $this->tempDir = str_replace('\\', '/', sys_get_temp_dir()) . '/server_disk_agent_test_' . uniqid();
        @mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_rejects_missing_or_invalid_hmac_signatures(): void
    {
        $this->get('/api/agent/health', ['Accept' => 'application/json'])->assertStatus(401);
        $this->get('/api/agent/server-disk-audit', ['Accept' => 'application/json'])->assertStatus(401);
        $this->postJson('/api/agent/server-disk-cleanup', ['paths' => ['/tmp/x.zip']])->assertStatus(401);
        $this->postJson('/api/agent/customer-packages/prune', [])->assertStatus(401);

        // Stale timestamp (>300s)
        $staleTs = (string) (time() - 600);
        $staleSig = hash_hmac('sha256', "GET./agent/server-disk-audit.{$staleTs}.", $this->secret);
        $this->get('/api/agent/server-disk-audit', [
            'Accept' => 'application/json',
            'X-Agent-Timestamp' => $staleTs,
            'X-Agent-Signature' => $staleSig,
        ])->assertStatus(401);

        // Unconfigured secret fails closed
        config(['deployment.server_disk_agent.secret' => '']);
        $this->get('/api/agent/health', array_merge(['Accept' => 'application/json'], $this->sign('GET', '/agent/health')))->assertStatus(401);
    }

    public function test_health_and_audit_accept_remote_agent_client_signature_format(): void
    {
        $oldBackup = $this->tempDir . '/saas-platform.backup-20261201';
        @mkdir($oldBackup, 0777, true);
        file_put_contents($oldBackup . '/dump.txt', str_repeat('a', 1024));
        file_put_contents($this->tempDir . '/.env', 'APP_KEY=secret');

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.scan_overrides' => [
                'deploy_artifacts_releases' => [$this->tempDir . '/*.backup-*', $this->tempDir . '/.env'],
                'system_webserver_logs' => [],
                'package_build_caches' => [],
                'temp_and_migrated_backups' => [],
            ],
        ]);

        $this->get('/api/agent/health', array_merge(['Accept' => 'application/json'], $this->sign('GET', '/agent/health')))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('agent', 'server-disk-agent')
            ->assertJsonStructure(['disk' => ['total_bytes', 'used_bytes', 'free_bytes', 'used_percent']]);

        $resp = $this->get('/api/agent/server-disk-audit', array_merge(['Accept' => 'application/json'], $this->sign('GET', '/agent/server-disk-audit')))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('categories.0.key', 'deploy_artifacts_releases')
            ->assertJsonCount(1, 'categories.0.items')
            ->assertJsonPath('categories.0.items.0.path', $oldBackup)
            ->assertJsonPath('categories.0.items.0.size_bytes', 1024);

        $this->assertCount(4, $resp->json('categories'));
    }

    public function test_cleanup_deletes_only_safe_paths_and_records_audit_log(): void
    {
        $reclaimableFile = $this->tempDir . '/old-release.tar.gz';
        file_put_contents($reclaimableFile, str_repeat('z', 2048));
        $protectedEnv = $this->tempDir . '/.env';
        file_put_contents($protectedEnv, 'KEEP_ME=1');

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.scan_overrides' => [
                'deploy_artifacts_releases' => [],
                'system_webserver_logs' => [],
                'package_build_caches' => [],
                'temp_and_migrated_backups' => [],
            ],
        ]);

        // Empty selection rejected
        $emptyBody = json_encode(['categories' => [], 'paths' => []], JSON_UNESCAPED_UNICODE);
        $this->postJson(
            '/api/agent/server-disk-cleanup',
            ['categories' => [], 'paths' => []],
            $this->sign('POST', '/agent/server-disk-cleanup', $emptyBody)
        )->assertStatus(422);

        $payload = [
            'categories' => ['temp_and_migrated_backups'],
            'paths' => [$reclaimableFile, $protectedEnv, '/var/lib/mysql/ibdata1', '/tmp/../../etc/passwd'],
            'actor' => 'admin#1',
        ];
        $bodyJson = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $this->postJson(
            '/api/agent/server-disk-cleanup',
            $payload,
            $this->sign('POST', '/agent/server-disk-cleanup', $bodyJson)
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('reclaimed_bytes', 2048)
            ->assertJsonStructure(['disk_before', 'disk_after']);

        $this->assertFileDoesNotExist($reclaimableFile);
        $this->assertFileExists($protectedEnv);

        $this->assertDatabaseHas('audit_log_entries', [
            'action' => 'server_disk_agent.cleanup',
            'actor_identifier' => 'admin#1',
        ]);
    }

    public function test_path_safety_guard_blocks_protected_paths(): void
    {
        $service = app(ServerDiskAgentService::class);

        $this->assertTrue($service->isSafePath('/var/log/syslog.1'));
        $this->assertTrue($service->isSafePath('/var/www/saas-platform.backup-20261201'));
        $this->assertFalse($service->isSafePath('/var/lib/mysql/ibdata1'));
        $this->assertFalse($service->isSafePath('/var/www/saas-platform/.env'));
        $this->assertFalse($service->isSafePath('/var/www/saas-platform/storage/app/public/logo.png'));
        $this->assertFalse($service->isSafePath('/var/www/customer-site/storage/app/public/a.jpg'));
        $this->assertFalse($service->isSafePath('/var/www/deployment-system/persistent/database/db.sqlite'));
        $this->assertFalse($service->isSafePath('/var/log/../../etc/passwd'));
    }

    public function test_prune_customer_packages_keeps_newest_five_and_protects_active_package(): void
    {
        $packagesDir = $this->tempDir . '/install-packages';
        @mkdir($packagesDir, 0777, true);

        $versions = ['1.1.25', '1.1.26', '1.1.27', '1.1.28', '1.1.29', '1.1.30', '1.1.31', '1.1.32'];
        $files = [];
        foreach ($versions as $idx => $ver) {
            $path = $packagesDir . "/customer-site-v{$ver}.zip";
            file_put_contents($path, str_repeat((string) $idx, 512));
            touch($path, time() - ((count($versions) - $idx) * 60));
            $files[$ver] = $path;
        }

        // Mark v1.1.25 (oldest) as in-use via lock sidecar, and v1.1.26 via protected_paths.
        file_put_contents($files['1.1.25'] . '.in-use', 'active');

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.customer_packages_glob' => $packagesDir . '/*.zip',
            'deployment.server_disk_agent.customer_packages_keep' => 5,
            'deployment.server_disk_agent.saas_platform_env_path' => '',
        ]);

        // Dry run keeps all files intact
        $dryPayload = [
            'dry_run' => true,
            'protected_paths' => [$files['1.1.26']],
            'actor' => 'agent#dry',
        ];
        $this->postJson(
            '/api/agent/customer-packages/prune',
            $dryPayload,
            $this->sign('POST', '/agent/customer-packages/prune', (string) json_encode($dryPayload, JSON_UNESCAPED_UNICODE))
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('keep_count', 5)
            ->assertJsonPath('total_packages', 8)
            ->assertJsonCount(5, 'kept_paths')
            ->assertJsonCount(2, 'protected_paths')
            ->assertJsonCount(1, 'pruned_paths')
            ->assertJsonPath('deleted_count', 0);

        foreach ($files as $path) {
            $this->assertFileExists($path);
        }

        // Real execution deletes only v1.1.27 (older than newest 5 and not active/protected)
        $execPayload = [
            'dry_run' => false,
            'protected_paths' => [$files['1.1.26']],
            'actor' => 'agent#exec',
        ];
        $this->postJson(
            '/api/agent/customer-packages/prune',
            $execPayload,
            $this->sign('POST', '/agent/customer-packages/prune', (string) json_encode($execPayload, JSON_UNESCAPED_UNICODE))
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('dry_run', false)
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('reclaimed_bytes', 512)
            ->assertJsonPath('pruned_paths.0', $files['1.1.27']);

        $this->assertFileDoesNotExist($files['1.1.27']);
        $this->assertFileExists($files['1.1.25']);
        $this->assertFileExists($files['1.1.26']);
        foreach (['1.1.28', '1.1.29', '1.1.30', '1.1.31', '1.1.32'] as $keptVer) {
            $this->assertFileExists($files[$keptVer]);
        }

        $this->assertDatabaseHas('audit_log_entries', [
            'action' => 'server_disk_agent.customer_packages_pruned',
            'actor_identifier' => 'agent#exec',
        ]);
    }

    public function test_cleanup_skips_protected_customer_package_paths(): void
    {
        $packagesDir = $this->tempDir . '/install-packages';
        @mkdir($packagesDir, 0777, true);
        $activePkg = $packagesDir . '/customer-site-v1.1.30.zip';
        file_put_contents($activePkg, str_repeat('p', 256));

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.customer_packages_glob' => $packagesDir . '/*.zip',
        ]);

        $payload = [
            'paths' => [$activePkg],
            'protected_paths' => [$activePkg],
            'actor' => 'admin#1',
        ];
        $this->postJson(
            '/api/agent/server-disk-cleanup',
            $payload,
            $this->sign('POST', '/agent/server-disk-cleanup', (string) json_encode($payload, JSON_UNESCAPED_UNICODE))
        )->assertOk()
            ->assertJsonPath('deleted_count', 0)
            ->assertJsonPath('skipped_paths.0', $activePkg);

        $this->assertFileExists($activePkg);
    }

    public function test_cleanup_merges_categories_and_explicit_paths_and_audit_reports_retention(): void
    {
        $packagesDir = $this->tempDir . '/install-packages';
        @mkdir($packagesDir, 0777, true);
        foreach (['1.1.25', '1.1.26', '1.1.27', '1.1.28', '1.1.29', '1.1.30'] as $idx => $ver) {
            $p = $packagesDir . "/customer-site-v{$ver}.zip";
            file_put_contents($p, str_repeat((string) $idx, 256));
            touch($p, time() - ((6 - $idx) * 60));
        }

        $oldBackup = $this->tempDir . '/site.backup-20261201';
        @mkdir($oldBackup, 0777, true);
        file_put_contents($oldBackup . '/dump.sql', str_repeat('b', 512));

        $oldLog = $this->tempDir . '/nginx-access.log.1';
        file_put_contents($oldLog, str_repeat('l', 256));

        config([
            'deployment.server_disk_agent.extra_allowed_roots' => [$this->tempDir],
            'deployment.server_disk_agent.customer_packages_glob' => $packagesDir . '/*.zip',
            'deployment.server_disk_agent.customer_packages_keep' => 5,
            'deployment.server_disk_agent.saas_platform_env_path' => '',
            'deployment.server_disk_agent.scan_overrides' => [
                'deploy_artifacts_releases' => [$this->tempDir . '/*.backup-*'],
                'system_webserver_logs' => [$this->tempDir . '/*.log.1'],
                'package_build_caches' => [],
                'temp_and_migrated_backups' => [],
            ],
        ]);

        $this->get('/api/agent/server-disk-audit', array_merge(['Accept' => 'application/json'], $this->sign('GET', '/agent/server-disk-audit')))
            ->assertOk()
            ->assertJsonPath('customer_packages_retention.keep_count', 5)
            ->assertJsonPath('customer_packages_retention.total_packages', 6)
            ->assertJsonPath('customer_packages_retention.kept_count', 5)
            ->assertJsonPath('customer_packages_retention.prunable_count', 1)
            ->assertJsonPath('customer_packages_retention.prunable_versions.0', 'v1.1.25');

        $payload = [
            'categories' => ['system_webserver_logs'],
            'paths' => [$oldBackup],
            'actor' => 'admin#1',
        ];
        $this->postJson(
            '/api/agent/server-disk-cleanup',
            $payload,
            $this->sign('POST', '/agent/server-disk-cleanup', (string) json_encode($payload, JSON_UNESCAPED_UNICODE))
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('reclaimed_bytes', 768);

        $this->assertFileDoesNotExist($oldLog);
        $this->assertDirectoryDoesNotExist($oldBackup);
    }

    /**
     * @return array<string, string>
     */
    private function sign(string $method, string $path, string $body = ''): array
    {
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [strtoupper($method), $path, $timestamp, $body]), $this->secret);

        return [
            'X-Agent-Timestamp' => $timestamp,
            'X-Agent-Signature' => $signature,
        ];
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
