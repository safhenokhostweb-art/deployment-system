<?php

namespace App\Console\Commands;

use App\Models\AuditLogEntry;
use App\Services\Ops\DiskUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Threshold-driven wrapper around the workspace Server Disk Janitor.
 *
 * The janitor already owns the allowlist and the protection rules (media,
 * databases, .env, active releases); this command only decides *when* it is
 * worth running with deletions enabled. It runs as the scheduler user (root
 * on the production host), because the janitor's useful targets include
 * root-owned rotated logs and deployment backups.
 *
 * Safety properties:
 * - nothing happens below the configured usage threshold;
 * - a destructive run is rate-limited by a small state file so a full disk
 *   cannot turn every scheduler tick into a full filesystem scan;
 * - --dry-run keeps the janitor's default (report-only) behaviour;
 * - janitor absence/failure is surfaced as a failed command and logged.
 */
class DiskGuard extends Command
{
    protected $signature = 'disk:guard
        {--force : Run even below the threshold/cooldown, and ignore the enabled switch}
        {--scheduled : Run routine age+retention cleanup even below the threshold (without pressure override)}
        {--dry-run : Report what the janitor would remove; delete nothing}';

    protected $description = 'Run the Server Disk Janitor when disk usage crosses the configured threshold';

    public function handle(DiskUsage $disk): int
    {
        $config = (array) config('deployment.disk_guard', []);

        if (! ($config['enabled'] ?? true) && ! $this->option('force')) {
            $this->info('Disk guard is disabled.');

            return self::SUCCESS;
        }

        $path = (string) ($config['path'] ?? '/');
        $threshold = (float) ($config['threshold_percent'] ?? 75);
        $emergency = (float) ($config['emergency_percent'] ?? 90);
        $usage = $disk->percent($path);

        $this->line(sprintf(
            'Disk usage on %s: %.1f%% (threshold %.1f%%).',
            $path,
            $usage,
            $threshold,
        ));

        $scheduled = (bool) $this->option('scheduled');
        $aboveThreshold = $usage >= $threshold;

        if (! $aboveThreshold && ! $this->option('force') && ! $scheduled) {
            $this->info('Disk usage is below the threshold; nothing to do.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $this->option('force') && ! $scheduled && $usage < $emergency && $this->insideCooldown($config)) {
            $this->info('A destructive janitor run happened recently; skipping until the cooldown expires.');

            return self::SUCCESS;
        }

        $binary = (string) ($config['janitor_binary'] ?? '/var/www/agents/bin/agent');
        $workspace = (string) ($config['janitor_workspace'] ?? '/var/www/agents');

        // Invoked through PHP explicitly, so the agent file itself is not
        // required to carry an executable bit (it is 0664 in production).
        if (! is_file($binary)) {
            $this->error("Server Disk Janitor is not available at {$binary}.");
            Log::error('disk guard: janitor binary is missing or not executable', ['binary' => $binary]);

            return self::FAILURE;
        }

        $pressure = $aboveThreshold || (bool) $this->option('force');
        $payload = ['dry_run' => $dryRun];
        if ($pressure) {
            $payload['pressure'] = true;
        }
        $policy = (string) ($config['janitor_policy'] ?? '');
        if ($policy !== '') {
            $payload['policy'] = $policy;
        }
        $retentionOverrides = $config['retention_overrides'] ?? [];
        if (is_array($retentionOverrides) && $retentionOverrides !== []) {
            $payload['retention_overrides'] = $retentionOverrides;
        }

        $command = [
            PHP_BINARY,
            $binary,
            'run',
            'disk.clean',
            '--target=server-disk-janitor',
            '--payload=' . json_encode($payload, JSON_UNESCAPED_SLASHES),
            '--json',
        ];

        $timeout = max(30, (int) ($config['timeout_seconds'] ?? 900));
        $startedAt = microtime(true);

        try {
            $result = Process::path($workspace)->timeout($timeout)->run($command);
        } catch (Throwable $e) {
            Log::error('disk guard: janitor could not be started', [
                'dry_run' => $dryRun,
                'binary' => $binary,
                'error' => $e->getMessage(),
            ]);
            $this->error('Disk janitor could not be started: ' . $e->getMessage());

            return self::FAILURE;
        }

        $duration = (int) round(microtime(true) - $startedAt);
        $after = $disk->percent($path);
        $succeeded = $result->successful();
        $janitorSummary = $this->parseJanitorSummary($result->output());

        $context = [
            'dry_run' => $dryRun,
            'scheduled' => $scheduled,
            'pressure' => $pressure,
            'usage_before' => round($usage, 2),
            'usage_after' => round($after, 2),
            'threshold' => $threshold,
            'exit_code' => $result->exitCode(),
            'duration_seconds' => $duration,
            'janitor_summary' => $janitorSummary,
            'output' => mb_substr(trim($result->output() . "\n" . $result->errorOutput()), 0, 4000),
        ];

        if ($succeeded) {
            Log::info('disk guard: janitor completed', $context);
            $freedLabel = $janitorSummary !== null
                ? sprintf(
                    ' deleted=%d, failed=%d, freed=%d bytes.',
                    $janitorSummary['entries_deleted'],
                    $janitorSummary['entries_failed'],
                    $janitorSummary['bytes_freed'],
                )
                : '';
            $this->info(sprintf(
                'Disk janitor completed%s; usage %.1f%% -> %.1f%%.%s',
                $dryRun ? ' (dry run)' : '',
                $usage,
                $after,
                $freedLabel,
            ));
            if (($janitorSummary['entries_failed'] ?? 0) > 0) {
                Log::warning('disk guard: janitor reported deletion failures', [
                    'entries_failed' => $janitorSummary['entries_failed'],
                    'findings' => $janitorSummary['findings'] ?? [],
                ]);
                $this->warn("Janitor reported {$janitorSummary['entries_failed']} deletion failure(s); check janitor report.");
            }
        } else {
            Log::error('disk guard: janitor failed', $context);
            $this->error('Disk janitor failed with exit code ' . $result->exitCode() . '.');
        }

        if ($succeeded && ! $dryRun) {
            $this->markRun($config);
        }

        try {
            AuditLogEntry::record(
                actorType: AuditLogEntry::ACTOR_SYSTEM,
                actorIdentifier: null,
                action: 'disk.guard_run',
                subjectType: null,
                subjectId: null,
                metadata: $context,
            );
        } catch (Throwable $e) {
            // A full disk is exactly when this write can fail; the file log
            // above is the durable evidence for that case.
            Log::warning('disk guard: audit entry could not be recorded', ['error' => $e->getMessage()]);
        }

        if (! $succeeded) {
            return self::FAILURE;
        }

        if (! $dryRun && $after >= $threshold && $after >= $usage) {
            $this->warn('Disk usage is still at or above the threshold after cleanup.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $config */
    private function insideCooldown(array $config): bool
    {
        $minutes = (int) ($config['min_interval_minutes'] ?? 60);
        if ($minutes <= 0) {
            return false;
        }

        $state = $this->readState($config);
        $last = isset($state['last_destructive_run_at'])
            ? strtotime((string) $state['last_destructive_run_at'])
            : false;

        return $last !== false && $last > time() - ($minutes * 60);
    }

    /** @param array<string, mixed> $config */
    private function markRun(array $config): void
    {
        $file = $this->statePath($config);
        $directory = dirname($file);
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        @file_put_contents($file, json_encode([
            'last_destructive_run_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @param array<string, mixed> $config */
    private function readState(array $config): array
    {
        $file = $this->statePath($config);
        if (! is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $config */
    private function statePath(array $config): string
    {
        return (string) ($config['state_path'] ?? storage_path('app/disk-guard.json'));
    }

    /**
     * Extract structured summary and warning findings from `agent run --json` output.
     *
     * @return array{entries_deleted: int, entries_failed: int, bytes_freed: int, entries_protected: int, findings: list<array<string, mixed>>}|null
     */
    private function parseJanitorSummary(string $stdout): ?array
    {
        $decoded = json_decode(trim($stdout), true);
        if (! is_array($decoded) || ! isset($decoded[0]['result']) || ! is_array($decoded[0]['result'])) {
            return null;
        }

        $result = $decoded[0]['result'];
        $summary = $result['data']['summary'] ?? null;
        if (! is_array($summary)) {
            return null;
        }

        $findings = [];
        foreach ((array) ($result['findings'] ?? []) as $finding) {
            if (is_array($finding) && (($finding['severity'] ?? 'info') !== 'info')) {
                $findings[] = $finding;
            }
        }

        return [
            'entries_deleted' => (int) ($summary['entries_deleted'] ?? 0),
            'entries_failed' => (int) ($summary['entries_failed'] ?? 0),
            'bytes_freed' => (int) ($summary['bytes_freed'] ?? 0),
            'entries_protected' => (int) ($summary['entries_protected'] ?? 0),
            'findings' => $findings,
        ];
    }
}
