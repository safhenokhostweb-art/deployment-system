<?php

declare(strict_types=1);

/**
 * Local Development Publisher Agent
 *
 * Runs ON a developer's own machine (Windows/Linux/macOS). Polls the
 * Deployment Hub over outbound HTTPS only — the Hub never connects back
 * to this machine, so nothing needs to be reachable from the internet.
 * A completely independent process/codebase from the Hub's Laravel app
 * and from the production Server Agent (agent/) — no shared dependency,
 * no shared runtime, plain PHP only.
 *
 * Usage:
 *   php agent.php install --hub=https://hub.example.test --id=<registration_id> --token=<registration_token> [--name=my-laptop]
 *       One-time self-registration. Writes config.php with hub_url/
 *       local_agent_id filled in. agent_token/signing_secret are issued
 *       only once an Admin approves this agent in the Hub — paste the
 *       values the Hub shows at that point into config.php yourself
 *       (this script never has network access to fetch them after the
 *       fact, by design — they are shown to a human exactly once).
 *
 *   php agent.php            # run continuously while you work — also watches
 *                            # mapped project folders and reports changes
 *   php agent.php --once     # poll a single time and exit
 *
 * Stop with Ctrl+C (or Task Scheduler's own stop signal) — the current
 * poll cycle finishes first (never mid `git add`/`git commit`), then the
 * process exits cleanly. See registerGracefulShutdown().
 */

require __DIR__ . '/lib/Security.php';
require __DIR__ . '/lib/Logger.php';
require __DIR__ . '/lib/SecretRedactor.php';
require __DIR__ . '/lib/Client.php';
require __DIR__ . '/lib/GitCommandException.php';
require __DIR__ . '/lib/JobMaxRuntimeExceededException.php';
require __DIR__ . '/lib/GitManager.php';
require __DIR__ . '/lib/RetryPolicy.php';
require __DIR__ . '/lib/GitTransportFailureClassifier.php';
require __DIR__ . '/lib/RetryableGitFetch.php';
require __DIR__ . '/lib/CommitManager.php';
require __DIR__ . '/lib/PushManager.php';
require __DIR__ . '/lib/IgnoreRules.php';
require __DIR__ . '/lib/SafetyChecker.php';
require __DIR__ . '/lib/GitStatusPorcelainV2Parser.php';
require __DIR__ . '/lib/WorkspaceInventoryScanner.php';
require __DIR__ . '/lib/WorkspaceInventoryReporter.php';
require __DIR__ . '/lib/LogTail.php';
require __DIR__ . '/lib/ShutdownSignal.php';
require __DIR__ . '/lib/InvalidProjectCacheException.php';
require __DIR__ . '/lib/ProjectConfigCache.php';
require __DIR__ . '/lib/ProjectConfigResolver.php';
require __DIR__ . '/lib/ProjectConfigSyncScheduler.php';
require __DIR__ . '/lib/LocalProjectStateReporter.php';
require __DIR__ . '/lib/SourceWorkspaceManager.php';
require __DIR__ . '/lib/SafeFilesystem.php';
require __DIR__ . '/lib/BuildWorkspace.php';
require __DIR__ . '/lib/DependencyRepositoryResolver.php';
require __DIR__ . '/lib/ScopedSshConfig.php';
require __DIR__ . '/lib/WorkspaceSourcePreparer.php';
require __DIR__ . '/lib/PinnedDependencyMaterializer.php';
require __DIR__ . '/lib/ArtifactFileManifest.php';
require __DIR__ . '/lib/ArtifactBuilder.php';
require __DIR__ . '/lib/ArtifactUploader.php';
require __DIR__ . '/lib/ExactCommitEvidence.php';
require __DIR__ . '/lib/PublishJobHeartbeatWorker.php';
require __DIR__ . '/lib/LocalBuildFailedException.php';
require __DIR__ . '/lib/ArtifactSourceResolver.php';
require __DIR__ . '/lib/ApplicationRoot.php';
require __DIR__ . '/lib/LocalBuildRunner.php';
require __DIR__ . '/lib/GitExactCommitSubtreeMaterializer.php';
require __DIR__ . '/lib/LinuxUpgradePackageMaterializer.php';
require __DIR__ . '/lib/LinuxUpgradeRunner.php';
require __DIR__ . '/lib/ServerAgentPackageMaterializer.php';
require __DIR__ . '/lib/RuntimeSnapshotCollector.php';

use LocalAgent\ArtifactBuilder;
use LocalAgent\ArtifactSourceResolver;
use LocalAgent\ArtifactUploader;
use LocalAgent\Client;
use LocalAgent\CommitManager;
use LocalAgent\GitCommandException;
use LocalAgent\GitManager;
use LocalAgent\IgnoreRules;
use LocalAgent\JobMaxRuntimeExceededException;
use LocalAgent\LocalBuildRunner;
use LocalAgent\LinuxUpgradePackageMaterializer;
use LocalAgent\LinuxUpgradeRunner;
use LocalAgent\SafeFilesystem;
use LocalAgent\ServerAgentPackageMaterializer;
use LocalAgent\Logger;
use LocalAgent\LogTail;
use LocalAgent\LocalProjectStateReporter;
use LocalAgent\ProjectConfigCache;
use LocalAgent\ProjectConfigResolver;
use LocalAgent\ProjectConfigSyncScheduler;
use LocalAgent\ShutdownSignal;
use LocalAgent\SourceWorkspaceManager;
use LocalAgent\PushManager;
use LocalAgent\PublishJobHeartbeatWorker;
use LocalAgent\SafetyChecker;
use LocalAgent\Security;
use LocalAgent\WorkspaceInventoryReporter;
use LocalAgent\WorkspaceInventoryScanner;
use LocalAgent\WorkspaceSourcePreparer;
use LocalAgent\RuntimeSnapshotCollector;

/**
 * Reported on every heartbeat so the Hub can flag a developer machine
 * running an outdated agent (check-and-notify only — see
 * config('deployment.latest_local_agent_version')'s own docblock on the
 * Hub side for why this never triggers an automatic download). Bump
 * when agent.php or lib/* changes in a way that matters operationally.
 */
const LOCAL_AGENT_VERSION = '1.5.7';

$configPath = __DIR__ . '/config.php';

if (($argv[1] ?? null) === 'install') {
    installCommand(array_slice($argv, 2), $configPath);
    exit(0);
}

if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config.php. Run `php agent.php install --hub=... --id=... --token=...` first, or copy config.example.php manually.\n");
    exit(1);
}

$config = require $configPath;

if (in_array('--heartbeat-only', $argv, true)) {
    try {
        $result = sendHeartbeatOnly($config);
        echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        exit($result['http_status'] === 200 && $result['hmac_verified'] ? 0 : 1);
    } catch (\Throwable) {
        // Never print config, response payloads, transport errors or secrets.
        echo json_encode(['mode' => 'heartbeat-only', 'result' => 'blocked', 'reason' => 'local_heartbeat_unavailable']), PHP_EOL;
        exit(1);
    }
}


if (($config['agent_token'] ?? '') === '' || str_starts_with((string) $config['agent_token'], 'CHANGE_ME')) {
    fwrite(STDERR, "config.php has no real agent_token yet — this agent is registered but not yet approved. Ask an Admin to approve it in the Hub's Local Agents page, then paste the shown agent_token/signing_secret into config.php.\n");
    exit(1);
}

$logger = new Logger($config['log_dir']);
$client = new Client(
    baseUrl: $config['hub_url'],
    localAgentId: $config['local_agent_id'],
    agentToken: $config['agent_token'],
    signingSecret: $config['signing_secret'],
    timeoutSeconds: $config['request_timeout_seconds'],
    logger: $logger,
);
// Root-cause fix: per-purpose, configurable command timeouts (a hung
// `git add -A` on a huge diff previously had only a flat, effectively
// unenforced ceiling) plus process-tree termination on Windows — see
// GitManager's own docblock. job_heartbeat_interval_seconds paces how
// often a long-running command's $onTick callback (wired below, in
// pollAndExecutePublish()) actually fires a PublishJob heartbeat.
$git = new GitManager(
    timeouts: [
        'status' => (int) ($config['git_status_timeout_seconds'] ?? 30),
        'add' => (int) ($config['git_add_timeout_seconds'] ?? 120),
        'commit' => (int) ($config['git_commit_timeout_seconds'] ?? 60),
        'push' => (int) ($config['git_push_timeout_seconds'] ?? 180),
        'pull' => (int) ($config['git_pull_timeout_seconds'] ?? 180),
        'fetch' => (int) ($config['git_fetch_timeout_seconds'] ?? 180),
        'checkout' => (int) ($config['git_checkout_timeout_seconds'] ?? 600),
    ],
    jobHeartbeatIntervalSeconds: (int) ($config['job_heartbeat_interval_seconds'] ?? 25),
);
$commits = new CommitManager($git);
$pushes = new PushManager($git);
$safety = new SafetyChecker();
// Root-cause fix (production has no access to repo.packagist.org,
// api.github.com, or the npm registry): built right after a successful
// publish (see pollAndExecutePublish()) — LocalBuildRunner runs
// composer/npm HERE (where they work), ArtifactBuilder assembles a
// complete, runtime-ready artifact, and the production Server Agent
// downloads the result instead of ever needing dependency/build tools
// or external registry access at all.
//
// Root-cause fix (v1.4.1): a Windows Scheduled Task's own PATH does not
// necessarily contain composer/npm/php even when an interactive shell's
// does (confirmed: Laragon's PATH additions are shell-session-scoped) —
// composer_command/npm_command/php_binary let an operator pin the exact
// executable(s) in config.php instead of depending on PATH resolution.
$composerCommand = resolveCommandArrayConfig($config, 'composer_command', ['composer']);
$npmCommand = resolveCommandArrayConfig($config, 'npm_command', ['npm']);
$phpBinary = resolvePhpBinaryConfig($config);
// Root-cause fix (v1.4.2): composer install/npm ci now run inside a
// disposable, isolated workspace under this — NEVER inside any
// project's own directory — so a file locked by Windows/VS Code/an
// editor inside the REAL node_modules/vendor can never block a publish;
// see BuildWorkspace's own docblock for the exact bug this fixes.
$workspaceBaseDir = str_replace('\\', '/', rtrim((string) ($config['workspace_base_dir'] ?? (sys_get_temp_dir() . '/DeploymentLocalAgent/builds')), '\\/'));
$workspaceTtlSeconds = (int) ($config['workspace_ttl_seconds'] ?? 86400);
// Root-cause fix (v1.4.2, npm process-tail on Windows): npm can finish
// all of its visible work and still be a genuinely live OS process for a
// long tail afterward (registry-client keep-alive sockets, the
// update-notifier check) — see GitManager's and LocalBuildRunner's own
// docblocks for the full, instrumented audit. This only ever grants MORE
// time to a build whose own output already shows it succeeded; it never
// weakens detection of an actually-stuck build.
$npmGracePeriodSeconds = (int) ($config['npm_grace_period_seconds'] ?? 120);
// Root-cause fix (customer-site large-project builds): composer/npm build
// timeouts default to 1800s (30 min) and are configurable via config.php
// for projects that legitimately need more.
$composerTimeoutSeconds = (int) ($config['composer_timeout_seconds'] ?? 1800);
$npmInstallTimeoutSeconds = (int) ($config['npm_install_timeout_seconds'] ?? 1800);
$npmBuildTimeoutSeconds = (int) ($config['npm_build_timeout_seconds'] ?? 1800);
$artifactUploader = new ArtifactUploader(
    new LocalBuildRunner(
        $git,
        $composerCommand,
        $npmCommand,
        $phpBinary,
        composerTimeoutSeconds: $composerTimeoutSeconds,
        npmInstallTimeoutSeconds: $npmInstallTimeoutSeconds,
        npmBuildTimeoutSeconds: $npmBuildTimeoutSeconds,
        logger: $logger,
        npmGracePeriodSeconds: $npmGracePeriodSeconds,
    ),
    new WorkspaceSourcePreparer($git, logger: $logger),
    new ArtifactBuilder(),
    $client,
    $logger,
    $workspaceBaseDir,
    $workspaceTtlSeconds,
    agentVersion: LOCAL_AGENT_VERSION,
    agentId: (string) $config['local_agent_id'],
);
$jobMaxRuntimeSeconds = (int) ($config['job_max_runtime_seconds'] ?? 1800);
// This is deliberately capped well below the Hub's default 120-second
// lease. The independent worker is primary protection; GitManager's
// callback below remains useful supplemental coverage.
$publishJobHeartbeatIntervalSeconds = min(30, max(5, (int) ($config['job_heartbeat_interval_seconds'] ?? 25)));

// Project config is downloaded from the Hub (single source of truth) and
// cached locally so the agent keeps working while the Hub is temporarily
// unreachable. The manually-authored `projects` array in config.php is
// kept only as a last-resort compatibility fallback — see
// syncProjectConfig() below and ProjectConfigResolver::resolve().
$cachePath = $config['cache_path'] ?? (dirname($config['log_dir']) . '/cache/projects.json');
$cache = new ProjectConfigCache($cachePath);
$projectConfigResolver = new ProjectConfigResolver($cache, $logger);
$legacyProjects = is_array($config['projects'] ?? null) ? $config['projects'] : [];

// Re-syncing on every single poll cycle downloaded and re-validated the
// full project list every 15s for no reason most of the time — this
// scheduler gates a real Hub round trip behind a TTL (default 5 minutes),
// a change in the Hub-reported config_version (piggybacked on the
// heartbeat this agent already sends every cycle), or an explicit
// `reload_config` Control Job. Startup (the first cycle) always syncs
// regardless. See ProjectConfigSyncScheduler.
$projectConfigTtlSeconds = (int) ($config['project_config_ttl_seconds'] ?? 300);
$syncScheduler = new ProjectConfigSyncScheduler($projectConfigTtlSeconds);
$lastSyncedAt = null;
$knownConfigVersion = null;
$reloadRequested = false;
$projects = [];
$projectStateReporter = new LocalProjectStateReporter();
$sourceWorkspaceManager = new SourceWorkspaceManager($git, $logger);

// Phase 2 (Workspace Inventory): a dedicated, coarser-cadence report from
// the read-only Phase 1 scanner — deliberately independent of the
// 15s-cadence heartbeat above (see WorkspaceInventoryReporter's own
// docblock: it never reports more often than this, and only reports at
// all when the scanned snapshot actually changed or this interval has
// elapsed since the last successful report).
$workspaceInventoryScanner = new WorkspaceInventoryScanner($git);
$workspaceInventoryIntervalSeconds = (int) ($config['workspace_inventory_interval_seconds'] ?? 60);
$workspaceInventoryReporter = new WorkspaceInventoryReporter($workspaceInventoryScanner, $client, $logger, $workspaceInventoryIntervalSeconds);

$runOnce = in_array('--once', $argv, true);

// Root-cause fix (Watchdog, section 9): lets the independent
// heartbeat-watchdog.php process find and safely tree-kill THIS specific
// process by PID if it ever hangs unresponsive — never by image name
// (which could kill an unrelated php.exe). Best-effort only: a stale file
// left behind by an unclean exit is harmless, since the watchdog always
// re-validates the PID still belongs to a php.exe process before acting
// on it.
$pidFilePath = dirname($config['log_dir']) . '/agent.pid';
@file_put_contents($pidFilePath, (string) getmypid());

$logger->info('Local Publisher Agent starting' . ($runOnce ? ' (single poll)' : ' (continuous)') . ' (v' . LOCAL_AGENT_VERSION . ')');

/** @var array<string, array<int, string>> $lastReportedChanges project_key => last file list reported this run */
$lastReportedChanges = [];
/** @var array<string, array{hash: string, at: int}> $lastReportedWorkspaceInventory project_key => last reported snapshot_hash + timestamp this run */
$lastReportedWorkspaceInventory = [];

$shuttingDown = false;
registerGracefulShutdown($logger, $shuttingDown);

do {
    // Heartbeat first (not after sync, as before) so this cycle's
    // config_version is known before deciding whether to sync — see
    // ProjectConfigSyncScheduler::shouldSync().
    $heartbeat = sendHeartbeat($client, $logger, $projectStateReporter->collect($git, $projects, $logger), $config, $projects);

    if ($syncScheduler->shouldSync($lastSyncedAt, $knownConfigVersion, $heartbeat['project_config_version'], $reloadRequested, time())) {
        $syncResult = syncProjectConfig($client, $cache, $projectConfigResolver, $logger, $legacyProjects);
        $projects = $syncResult['projects'];
        // Workspace lifecycle belongs to project synchronization, not to a
        // later Publish/Artifact Job. This also repairs a missing checkout
        // from a valid cache while the Hub is temporarily unavailable.
        $sourceWorkspaceManager->reconcile($projects);
        $lastSyncedAt = time();
        if ($syncResult['synced']) {
            $knownConfigVersion = $syncResult['config_version'];
            // A successful project sync may have updated project_id/mapping_id
            // or added new projects — force an immediate workspace inventory
            // report on the next cycle so the Hub's workspace_inventory_received_at
            // is updated and the "stale workspace report" check passes.
            $lastReportedWorkspaceInventory = [];
        }
    }
    // Consumed regardless of what triggered shouldSync() above — a
    // Control Job's reload request only ever needs to force exactly one
    // sync attempt, not every cycle from here on.
    $reloadRequested = false;

    try {
        pollAndExecutePublish($client, $git, $commits, $pushes, $safety, $artifactUploader, $projects, $logger, $jobMaxRuntimeSeconds, $configPath, $publishJobHeartbeatIntervalSeconds);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during poll cycle: ' . $e->getMessage());
    }

    try {
        pollAndDetectChanges($client, $git, $projects, $logger, $lastReportedChanges);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during change-detection cycle: ' . $e->getMessage());
    }

    try {
        $workspaceInventoryReporter->poll($projects, $lastReportedWorkspaceInventory);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during workspace inventory cycle: ' . $e->getMessage());
    }

    try {
        if (pollAndHandleControl($client, $git, $config, $projects, $configPath, $logger, $lastReportedWorkspaceInventory)) {
            $syncResult = syncProjectConfig($client, $cache, $projectConfigResolver, $logger, $legacyProjects);
            $projects = $syncResult['projects'];
            $sourceWorkspaceManager->reconcile($projects);
            $lastSyncedAt = time();
            if ($syncResult['synced']) {
                $knownConfigVersion = $syncResult['config_version'];
                $lastReportedWorkspaceInventory = [];
            }
            $workspaceInventoryReporter->poll($projects, $lastReportedWorkspaceInventory);
        } elseif ($lastReportedWorkspaceInventory === [] && $projects !== []) {
            $workspaceInventoryReporter->poll($projects, $lastReportedWorkspaceInventory);
        }
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during control-job poll cycle: ' . $e->getMessage());
    }

    // Root-cause fix (Deployment #184 — no channel from the Hub to the
    // Server Agent runtime at all): this Local Agent is the only
    // already-trusted, git-capable machine in the system, so it also
    // materializes exact-commit Server Agent (agent/) packages the Hub
    // asks for — see ServerAgentPackageMaterializer and
    // pollAndBuildServerAgentPackage()'s own docblock. Kept in its own
    // try/catch, same as every other independent poll cycle above.
    try {
        pollAndBuildServerAgentPackage($client, $git, $projects, $logger);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during Server Agent package build poll cycle: ' . $e->getMessage());
    }

    // Checked only here — once a full cycle has finished cleanly, never
    // mid-step — so a Ctrl+C (or a `restart` control job's own exit,
    // handled inside pollAndHandleControl()) can't land between `git add`
    // and `git commit`.
    if ($shuttingDown) {
        $logger->info('Local Publisher Agent shutting down gracefully.');
        @unlink($pidFilePath);
        exit(0);
    }

    if (!$runOnce) {
        sleep($config['poll_interval_seconds']);
    }
} while (!$runOnce);

function pollAndExecutePublish(Client $client, GitManager $git, CommitManager $commits, PushManager $pushes, SafetyChecker $safety, ArtifactUploader $artifactUploader, array $projects, Logger $logger, int $jobMaxRuntimeSeconds, string $configPath, int $heartbeatIntervalSeconds): void
{
    $response = $client->request('GET', '/api/local-agent/publish-jobs/next');

    if ($response['status'] !== 200) {
        $logger->warn("Poll returned HTTP {$response['status']}");

        return;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return; // nothing queued
    }

    $projectKey = $job['project_key'];
    $projectConfig = $projects[$projectKey] ?? null;
    $reportPath = "/api/local-agent/publish-jobs/{$job['id']}/report";
    $heartbeatPath = "/api/local-agent/publish-jobs/{$job['id']}/heartbeat";
    $heartbeatWorker = new PublishJobHeartbeatWorker((string) $job['id'], $configPath, $logger, $heartbeatIntervalSeconds, maxLifetimeSeconds: $jobMaxRuntimeSeconds + 120);
    $heartbeatWorker->start();
    $logger->info("Job {$job['id']}: publish claimed; independent heartbeat lifecycle started.");

    $reportTerminal = static function (array $payload) use ($client, $reportPath, $logger, $job): void {
        $status = (string) ($payload['status'] ?? 'unknown');
        $logger->info("Job {$job['id']}: reporting final state '{$status}'.");
        $client->request('POST', $reportPath, $payload);
        $logger->info("Job {$job['id']}: final state '{$status}' reported.");
    };

    try {

    if ($projectConfig === null) {
        $logger->error("Unknown project: job {$job['id']} references project_key '{$projectKey}', which is not present in the synchronized, cached, or legacy project configuration on this agent.");
        $reportTerminal([
            'status' => 'failed',
            'error_message' => "Unknown project_key '{$projectKey}' on this agent",
        ]);

        return;
    }

    $repositoryPath = $job['action'] === 'build_artifact'
        ? ArtifactSourceResolver::resolve($projectConfig, $projectKey)
        : ($projectConfig['source_workspace_path'] ?? $projectConfig['local_path'] ?? '');
    $remoteName = $projectConfig['remote_name'] ?? 'origin';
    $branch = $projectConfig['branch'] ?? 'main';
    $repositoryUrl = $projectConfig['repository_url'] ?? '';

    if (!is_dir($repositoryPath)) {
        $logger->error("Invalid source workspace: project '{$projectKey}' is configured with source_workspace_path '{$repositoryPath}', which does not exist on this machine.");
        $reportTerminal([
            'status' => 'failed',
            'error_message' => "Invalid local path '{$repositoryPath}' for project '{$projectKey}'",
        ]);

        return;
    }

    // Root-cause fix: fired periodically by GitManager::run() while a
    // long git command (add/commit/push/revert) is still in progress —
    // renews this job's Hub-side lease (see PublishJobService::heartbeat())
    // so a slow-but-alive command is never mistaken for an abandoned one
    // by deployments:recover-stale. Deliberately a *different* HTTP call
    // than the agent's own general heartbeat() — see agent.php's docblock
    // on sendHeartbeat().
    $onTick = static function () use ($client, $heartbeatPath, $logger, $job): void {
        $response = $client->request('POST', $heartbeatPath);
        if ($response['status'] !== 200) {
            $logger->warn("Job {$job['id']}: heartbeat returned HTTP {$response['status']}");
        }
    };

    $jobStartedAt = microtime(true);

        if (SafetyChecker::productionSourcePathForbidden($repositoryPath)) {
            $message = "مسیر ساخت انتشار اشتباه است. سیستم اجازه ساخت Artifact یا اجرای Git از مسیر سایت فعال را نمی‌دهد. لطفاً Source Workspace جداگانه تنظیم کنید: {$repositoryPath}";
            $logger->error("Job {$job['id']}: {$message}");
            $reportTerminal([
                'status' => 'failed',
                'error_message' => $message,
                'failure_code' => 'production_source_forbidden',
            ]);

            return;
        }

        if ($job['action'] === 'status_check') {
            $logger->info("Job {$job['id']}: checking git status for {$projectKey} at {$repositoryPath}");
            $rawFiles = $git->changedFiles($repositoryPath);
            $changedFiles = IgnoreRules::filter($rawFiles, IgnoreRules::loadPatterns($repositoryPath));
            // Phase 5.5: report what was discarded too, not just what
            // survived — the operator should see a blocked .env the same
            // way they see an allowed file, never just silence.
            $blockedFiles = array_values(array_diff($rawFiles, $changedFiles));
            $reportTerminal([
                'changed_files' => $changedFiles,
                'blocked_files' => $blockedFiles,
                'head_sha' => $git->lastCommitHash($repositoryPath),
                'branch' => $git->currentBranch($repositoryPath),
                'working_tree_clean' => $rawFiles === [],
            ]);
            $logger->info("Job {$job['id']}: reported " . count($changedFiles) . ' changed file(s), ' . count($blockedFiles) . ' blocked file(s)');

            return;
        }

        if ($job['action'] === 'build_artifact') {
            $commitHash = $job['artifact_commit_hash'] ?? null;
            $artifactBranch = $job['artifact_branch'] ?? $branch;
            if (!is_string($commitHash) || preg_match('/^[0-9a-f]{40}$/', $commitHash) !== 1) {
                throw new \RuntimeException('Artifact build job is missing a valid commit SHA.');
            }
            if (!is_string($artifactBranch) || $artifactBranch === '') {
                throw new \RuntimeException('Artifact build job is missing a valid branch.');
            }

            $logger->info("Job {$job['id']}: building artifact for {$projectKey} commit {$commitHash} from {$remoteName}/{$artifactBranch}; no commit or push will be performed.");
            $contract = is_array($job['dependency_contract'] ?? null) ? $job['dependency_contract'] : [];
            $mappings = [];
            foreach ($projects as $mappedKey => $mappedProject) {
                if (is_string($mappedProject['repository_url'] ?? null)) $mappings[$mappedKey] = [
                    'repository_url' => $mappedProject['repository_url'],
                    'source_workspace_path' => $mappedProject['source_workspace_path'] ?? $mappedProject['local_path'] ?? null,
                    'remote_name' => $mappedProject['remote_name'] ?? 'origin',
                    'branch' => $mappedProject['branch'] ?? null,
                ];
            }
            $evidenceContract = is_array($job['evidence_contract'] ?? null) ? $job['evidence_contract'] : [];
            $artifactResult = $artifactUploader->buildAndUploadRemoteCommit($projectKey, $repositoryPath, $repositoryUrl, $remoteName, $commitHash, $artifactBranch, (string) $job['id'], $onTick, $projectConfig['application_root'] ?? '.', $contract, $projectConfig['dependency_allowlist'] ?? [], $mappings, $evidenceContract);

            if (!$artifactResult['succeeded']) {
                $logger->error("Job {$job['id']}: artifact build failed [{$artifactResult['failureCode']}]: {$artifactResult['message']}");
                $reportTerminal([
                    'status' => 'failed',
                    'error_message' => $artifactResult['message'],
                    'failure_code' => $artifactResult['failureCode'],
                    'output' => '[artifact] FAILED: ' . $artifactResult['message'],
                ]);

                return;
            }

            $reportTerminal(['status' => 'succeeded', 'commit_hash' => $commitHash, 'output' => '[artifact] uploaded: ' . $artifactResult['message'], 'evidence' => $artifactResult['evidence'] ?? null]);
            $logger->info("Job {$job['id']}: artifact built for {$commitHash}");

            return;
        }

        if ($job['action'] === 'publish') {
            $logger->info("Job {$job['id']}: publishing {$projectKey} ({$repositoryPath})");
            $logger->info("Job {$job['id']}: validation started.");
            $noSourceChange = ($job['no_source_change'] ?? false) === true;
            if ($noSourceChange) {
                $expectedHead = $job['expected_head_sha'] ?? null;
                $expectedBranch = $job['expected_branch'] ?? null;
                if (!is_string($expectedHead) || !is_string($expectedBranch)) {
                    throw new \RuntimeException('Refusing no-source-change publish: verified review evidence is missing.');
                }
                $commitHash = $safety->assertSafeToPublishVerifiedHead($git, $repositoryPath, $expectedBranch, $expectedHead);
                $changedFiles = [];
            } else {
                $safety->assertSafeToPublish($git, $repositoryPath, $branch);
                $changedFiles = IgnoreRules::filter($git->changedFiles($repositoryPath), IgnoreRules::loadPatterns($repositoryPath));
            }
            // Phase 5.5: only commit when there is something new to commit
            // — a retry after "commit succeeded, push failed" has nothing
            // left to add (the previous attempt already committed it), and
            // should just retry the push rather than fail again on
            // CommitManager's own "nothing to commit" guard.
            if ($changedFiles !== []) {
                $commits->addAndCommit($repositoryPath, $changedFiles, (string) $job['commit_message'], $onTick);
            }

            assertWithinMaxRuntime($jobStartedAt, $jobMaxRuntimeSeconds, (string) $job['id'], $logger);

            $output = $noSourceChange ? 'No source changes: publishing verified existing commit without git commit or push.' : $pushes->push($repositoryPath, $remoteName, $branch, $onTick);
            $commitHash ??= $git->lastCommitHash($repositoryPath);

            // Root-cause fix (production has no access to
            // repo.packagist.org, api.github.com, or the npm registry):
            // the push to GitHub already succeeded at this point, but the
            // publish itself is now only reported `succeeded` once the
            // full local build + artifact pipeline (composer/npm,
            // archive+assembly, upload) has ALSO succeeded — production
            // depends entirely on that artifact existing now that it can
            // never run composer/npm itself, so a broken build here is a
            // genuine publish failure, not a side note.
            $contract = is_array($job['dependency_contract'] ?? null) ? $job['dependency_contract'] : [];
            $mappings = [];
            foreach ($projects as $mappedKey => $mappedProject) {
                if (is_string($mappedProject['repository_url'] ?? null)) $mappings[$mappedKey] = [
                    'repository_url' => $mappedProject['repository_url'],
                    'source_workspace_path' => $mappedProject['source_workspace_path'] ?? $mappedProject['local_path'] ?? null,
                    'remote_name' => $mappedProject['remote_name'] ?? 'origin',
                    'branch' => $mappedProject['branch'] ?? null,
                ];
            }
            $artifactResult = $artifactUploader->buildAndUploadRemoteCommit($projectKey, $repositoryPath, $repositoryUrl, $remoteName, $commitHash, $branch, (string) $job['id'], $onTick, $projectConfig['application_root'] ?? '.', $contract, $projectConfig['dependency_allowlist'] ?? [], $mappings);

            if (!$artifactResult['succeeded']) {
                $logger->error("Job {$job['id']}: publish failed at the artifact stage [{$artifactResult['failureCode']}]: {$artifactResult['message']}");
                $reportTerminal([
                    'status' => 'failed',
                    'error_message' => $artifactResult['message'],
                    'failure_code' => $artifactResult['failureCode'],
                    'output' => $output . "\n[artifact] FAILED: " . $artifactResult['message'],
                ]);

                return;
            }

            $output .= "\n[artifact] uploaded: " . $artifactResult['message'];

            $reportTerminal(['status' => 'succeeded', 'commit_hash' => $commitHash, 'output' => $output]);
            $logger->info("Job {$job['id']}: published as {$commitHash}");

            return;
        }

        if ($job['action'] === 'rollback') {
            $logger->info("Job {$job['id']}: rolling back {$projectKey} ({$repositoryPath})");
            $safety->assertSafeToPublish($git, $repositoryPath, $branch);
            $lastCommit = $git->lastCommitHash($repositoryPath);
            $revertCommit = $commits->revert($repositoryPath, $lastCommit, $onTick);

            assertWithinMaxRuntime($jobStartedAt, $jobMaxRuntimeSeconds, (string) $job['id'], $logger);

            $output = $pushes->push($repositoryPath, $remoteName, $branch, $onTick);

            $reportTerminal(['status' => 'succeeded', 'commit_hash' => $revertCommit, 'output' => $output]);
            $logger->info("Job {$job['id']}: reverted {$lastCommit} as {$revertCommit}");

            return;
        }

        $logger->error("Job {$job['id']}: unknown action '{$job['action']}'");
        $reportTerminal(['status' => 'failed', 'error_message' => "Unknown action '{$job['action']}'"]);
    } catch (\LocalAgent\LocalBuildFailedException $e) {
        $logger->error("Job {$job['id']} artifact source resolution failed [{$e->failureCode}]: " . $e->getMessage());
        $reportTerminal([
            'status' => 'failed',
            'error_message' => $e->getMessage(),
            'failure_code' => $e->failureCode,
        ]);
    } catch (GitCommandException $e) {
        // Distinct failure_code so the Hub can tell "the agent's own
        // command timed out" (this) apart from a plain git failure (a
        // merge conflict, a rejected push, ...) and from a
        // deployments:recover-stale-inferred `abandoned` (the agent never
        // came back to report anything at all).
        $logger->error("Job {$job['id']} " . ($e->timedOut ? 'timed out' : 'failed') . ': ' . $e->getMessage());
        $reportTerminal([
            'status' => 'failed',
            'error_message' => $e->getMessage(),
            'failure_code' => $e->timedOut ? 'process_timeout' : null,
        ]);
    } catch (JobMaxRuntimeExceededException $e) {
        $logger->error("Job {$job['id']}: " . $e->getMessage());
        $reportTerminal([
            'status' => 'failed',
            'error_message' => $e->getMessage(),
            'failure_code' => 'process_timeout',
        ]);
    } catch (\Throwable $e) {
        $logger->error("Job {$job['id']} failed: " . $e->getMessage());
        $reportTerminal(['status' => 'failed', 'error_message' => $e->getMessage()]);
    } finally {
        $heartbeatWorker->stop();
    }
}

/**
 * Root-cause fix (defense in depth): a hard, whole-job wall-clock ceiling
 * on top of every individual git command's own timeout — catches a
 * publish/rollback that's cumulatively run too long even though no single
 * command exceeded its own limit. Checked between steps (add/commit,
 * then push), never mid-command.
 */
function assertWithinMaxRuntime(float $jobStartedAt, int $jobMaxRuntimeSeconds, string $jobId, Logger $logger): void
{
    $elapsed = microtime(true) - $jobStartedAt;

    if ($elapsed >= $jobMaxRuntimeSeconds) {
        throw new JobMaxRuntimeExceededException("Job {$jobId} exceeded the maximum allowed runtime of {$jobMaxRuntimeSeconds}s (elapsed " . round($elapsed) . 's).');
    }
}

/**
 * Phase 5.2: the file watcher. Reuses the exact same GitManager::changedFiles()
 * (`git status --porcelain`) the manual status_check flow already relies
 * on — no separate filesystem-event dependency, no new poll interval.
 * Only reports when the ignore-filtered file list is non-empty AND
 * differs from what this process already reported for that project, so
 * a developer who keeps saving the same unfinished edit doesn't get a
 * fresh Hub notification every poll cycle.
 *
 * @param array<string, array<int, string>> $lastReportedChanges
 */
function pollAndDetectChanges(Client $client, GitManager $git, array $projects, Logger $logger, array &$lastReportedChanges): void
{
    foreach ($projects as $projectKey => $projectConfig) {
        $repositoryPath = $projectConfig['source_workspace_path'] ?? $projectConfig['local_path'] ?? '';
        if (SafetyChecker::productionSourcePathForbidden($repositoryPath)) {
            $logger->error("Change detection disabled for '{$projectKey}': production-like paths can never be Git sources ({$repositoryPath}).");
            continue;
        }

        if (!is_dir($repositoryPath)) {
            $logger->warn("Invalid local path: project '{$projectKey}' is configured with local_path '{$repositoryPath}', which does not exist on this machine — skipping change detection for it.");

            continue;
        }

        try {
            $changedFiles = IgnoreRules::filter($git->changedFiles($repositoryPath), IgnoreRules::loadPatterns($repositoryPath));
        } catch (\Throwable $e) {
            $logger->warn("Watch: could not read git status for {$projectKey} at {$repositoryPath}: " . $e->getMessage());

            continue;
        }

        $previous = $lastReportedChanges[$projectKey] ?? null;

        if ($changedFiles === [] || $changedFiles === $previous) {
            continue;
        }

        $response = $client->request('POST', '/api/local-agent/change-detections', [
            'project_key' => $projectKey,
            'changed_files' => $changedFiles,
        ]);

        if ($response['status'] !== 200) {
            $logger->warn("Watch: reporting changes for {$projectKey} returned HTTP {$response['status']}");

            continue;
        }

        $lastReportedChanges[$projectKey] = $changedFiles;
        $logger->info("Watch: reported " . count($changedFiles) . " changed file(s) for {$projectKey}");
    }
}

/**
 * Phase 5.3: the Hub's only channel to remotely act on this running
 * process — polled every cycle like publish jobs and change detection,
 * since there is deliberately no inbound path to a developer's machine.
 *
 * @param array<string, array{hash: string, at: int}> $lastReportedWorkspaceInventory
 *     Passed by reference so a trigger_workspace_inventory job can clear
 *     it and force an immediate report on the next cycle.
 * @return bool true when a `reload_config` job was claimed this cycle —
 *     the caller forces a project-config sync attempt starting next
 *     cycle (see ProjectConfigSyncScheduler's $reloadRequested param).
 *     This is also the "manual reload command": an Admin has no other
 *     way to reach this process, so clicking "Force Config Reload" in
 *     the Hub (which queues exactly this job) *is* the manual command.
 */
function pollAndHandleControl(Client $client, GitManager $git, array $config, array $projects, string $configPath, Logger $logger, array &$lastReportedWorkspaceInventory): bool
{
    $response = $client->request('GET', '/api/local-agent/control-jobs/next');

    if ($response['status'] !== 200) {
        $logger->warn("Control-job poll returned HTTP {$response['status']}");

        return false;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return false; // nothing queued
    }

    $reportPath = "/api/local-agent/control-jobs/{$job['id']}/report";

    try {
        if ($job['action'] === 'fetch_logs') {
            $logger->info("Control job {$job['id']}: fetching recent log output");
            $output = LogTail::tail($config['log_dir'], 200);
            $client->request('POST', $reportPath, ['status' => 'succeeded', 'output' => $output]);

            return false;
        }

        if ($job['action'] === 'restart') {
            $logger->info("Control job {$job['id']}: restart requested — reporting success, then exiting");
            $client->request('POST', $reportPath, ['status' => 'succeeded', 'output' => 'Restarting now.']);
            // Deliberately non-zero: Task Scheduler's RestartOnFailure must
            // reliably relaunch this process regardless of how it defines
            // "successful completion" for a 0-exit process.
            exit(1);
        }

        if ($job['action'] === 'reload_config') {
            $logger->info("Control job {$job['id']}: configuration reload requested — resynchronizing on the next cycle");
            $client->request('POST', $reportPath, ['status' => 'succeeded', 'output' => 'Project configuration will be resynchronized now.']);

            return true;
        }

        if ($job['action'] === 'trigger_workspace_inventory') {
            $logger->info("Control job {$job['id']}: workspace inventory report trigger requested — forcing immediate report");
            $client->request('POST', $reportPath, ['status' => 'succeeded', 'output' => 'Workspace inventory report will be sent now.']);
            // Clear the last-reported state so the next workspace inventory
            // cycle sends a fresh report for all projects (same effect as a
            // successful project sync — see agent.php main loop).
            $lastReportedWorkspaceInventory = [];

            return false;
        }

        if ($job['action'] === 'upgrade') {
            $expectedVersion = (string) ($job['expected_version'] ?? '');
            $expectedCommit = (string) ($job['expected_commit_hash'] ?? '');
            $expectedBranch = (string) ($job['expected_branch'] ?? '');
            $repositoryMapping = (string) ($job['repository_mapping'] ?? '');
            $logger->info("Control job {$job['id']}: applying official Linux Local Agent upgrade to {$expectedVersion}");
            $result = (new LinuxUpgradeRunner(new LinuxUpgradePackageMaterializer($git)))->upgrade(
                $projects,
                $expectedVersion,
                $expectedCommit,
                $expectedBranch,
                $repositoryMapping,
                dirname($configPath),
                function (array $package) use ($client, $reportPath, $expectedVersion): void {
                    $startReport = $client->request('POST', $reportPath, [
                        'status' => 'started',
                        'output' => "Exact-commit Linux upgrade to {$expectedVersion} validated; activation is starting.",
                        'source_commit' => $package['source_commit'],
                        'package_tree_hash' => $package['package_tree_hash'],
                        'repository_mapping' => $package['repository_mapping'],
                    ]);
                    if ($startReport['status'] !== 200) {
                        throw new \RuntimeException("Hub rejected the upgrade start report with HTTP {$startReport['status']}.");
                    }
                },
            );
            $logger->info("Control job {$job['id']}: upgrade activated from {$result['old_version']} to {$result['new_version']}; exiting so systemd restarts deployment-agent.service");
            exit(1);
        }

        $logger->error("Control job {$job['id']}: unknown action '{$job['action']}'");
        $client->request('POST', $reportPath, ['status' => 'failed', 'error_message' => "Unknown action '{$job['action']}'"]);

        return false;
    } catch (\Throwable $e) {
        $logger->error("Control job {$job['id']} failed: " . $e->getMessage());
        $client->request('POST', $reportPath, ['status' => 'failed', 'error_message' => $e->getMessage()]);

        return false;
    }
}

/**
 * Root-cause fix (Deployment #184): materializes and uploads one
 * exact-commit Server Agent (agent/) package on request — the same
 * "isolated repo, exact-commit git archive, per-file blob-hash verify"
 * contract ServerAgentPackageMaterializer already proves, plus a small,
 * deterministic zip (no vendor/, no build step — this is plain PHP
 * source) uploaded to the Hub. Never activates anything itself: this
 * Local Agent has no relationship to any Server Agent's runtime — it
 * only proves and delivers the bytes.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function pollAndBuildServerAgentPackage(Client $client, GitManager $git, array $projects, Logger $logger): void
{
    $response = $client->request('GET', '/api/local-agent/server-agent-package-jobs/next');

    if ($response['status'] !== 200) {
        $logger->warn("Server Agent package build poll returned HTTP {$response['status']}");

        return;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return; // nothing queued
    }

    $reportPath = "/api/local-agent/server-agent-package-jobs/{$job['id']}/report";
    $commit = (string) ($job['commit_hash'] ?? '');
    $branch = (string) ($job['branch'] ?? '');
    $agentVersion = (string) ($job['agent_version'] ?? '');
    $repositoryMapping = (string) ($job['repository_mapping'] ?? '');

    try {
        $logger->info("Server Agent package build job {$job['id']}: materializing {$repositoryMapping}@{$commit} as {$agentVersion}");

        // Root-cause fix (Production job #1 — "Class SafeFilesystem not
        // found"): the deterministic-zip step now lives as a plain,
        // directly-testable, already-namespaced method on
        // ServerAgentPackageMaterializer itself
        // (ServerAgentPackageMaterializer::buildZip()) instead of an
        // inline closure defined here in agent.php's own global
        // namespace, where a bare SafeFilesystem:: reference has no
        // implicit import to resolve against.
        $materializer = new ServerAgentPackageMaterializer($git);
        $result = $materializer->withPackage(
            $projects,
            $repositoryMapping,
            $branch,
            $commit,
            $agentVersion,
            [$materializer, 'buildZip'],
        );

        $client->request('POST', $reportPath, [
            'status' => 'succeeded',
            'commit_hash' => $result['source_commit'],
            'repository_mapping' => $repositoryMapping,
            'agent_version' => $agentVersion,
            'tree_hash' => $result['tree_hash'],
            'checksum_sha256' => $result['checksum_sha256'],
            'size_bytes' => $result['size_bytes'],
            'content_base64' => base64_encode($result['content']),
        ]);
        $logger->info("Server Agent package build job {$job['id']}: uploaded {$result['size_bytes']} bytes for {$repositoryMapping}@{$result['source_commit']}.");
    } catch (\Throwable $e) {
        $logger->error("Server Agent package build job {$job['id']} failed: " . $e->getMessage());
        $client->request('POST', $reportPath, ['status' => 'failed', 'error_message' => $e->getMessage()]);
    }
}

/**
 * Windows has no pcntl extension — sapi_windows_set_ctrl_handler() is
 * its equivalent (PHP 7.4+), firing on Ctrl+C/Break/Close/Logoff/
 * Shutdown. Linux/macOS use pcntl_signal() behind its own extension
 * guard. Either way this only ever flips a flag the main loop checks
 * between full cycles (see the `do { ... } while` above) — never
 * interrupts a step in progress.
 *
 * @param bool $shuttingDown passed by reference so the registered
 *     callback can flip the caller's own loop-control variable
 */
function registerGracefulShutdown(Logger $logger, bool &$shuttingDown): void
{
    if (function_exists('sapi_windows_set_ctrl_handler')) {
        sapi_windows_set_ctrl_handler(function (int $event) use ($logger, &$shuttingDown): void {
            ShutdownSignal::handle($logger, $shuttingDown, 'event', $event);
        });

        return;
    }

    if (extension_loaded('pcntl') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $handler = function (int $signal) use ($logger, &$shuttingDown): void {
            ShutdownSignal::handle($logger, $shuttingDown, 'signal', $signal);
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }
}

/**
 * Project configuration source of truth: the Hub, via
 * GET /api/local-agent/projects. Downloads and validates this agent's
 * assigned projects, caches them locally, and returns them for this
 * cycle's use. Falls back — in order — to the last good local cache, then
 * to the manually-authored `projects` array in config.php (compatibility
 * only), whenever the Hub can't be reached or its response is malformed.
 * Never throws: every failure path is caught and logged, returning
 * whatever configuration source is still usable (or [] if none is).
 *
 * Only called when ProjectConfigSyncScheduler::shouldSync() says so —
 * not on every cycle — so `synced: false` here always means a *real*
 * sync attempt failed this cycle, not that one was merely skipped.
 *
 * @param array<string, array{local_path: string, remote_name: string, branch: string}> $legacyProjects
 * @return array{projects: array<string, array{local_path: string, remote_name: string, branch: string}>, config_version: string|null, synced: bool}
 */
function syncProjectConfig(Client $client, ProjectConfigCache $cache, ProjectConfigResolver $resolver, Logger $logger, array $legacyProjects): array
{
    try {
        $response = $client->request('GET', '/api/local-agent/projects');
    } catch (\Throwable $e) {
        $logger->warn('Hub unavailable for project sync: ' . $e->getMessage());

        return ['projects' => $resolver->resolve($legacyProjects), 'config_version' => null, 'synced' => false];
    }

    if ($response['status'] !== 200) {
        $logger->error("Synchronization failure: Hub returned HTTP {$response['status']} for /api/local-agent/projects.");

        return ['projects' => $resolver->resolve($legacyProjects), 'config_version' => null, 'synced' => false];
    }

    $rawProjects = $response['body']['projects'] ?? null;
    if (!is_array($rawProjects)) {
        $logger->error('Synchronization failure: malformed response from Hub (missing "projects" array).');

        return ['projects' => $resolver->resolve($legacyProjects), 'config_version' => null, 'synced' => false];
    }

    try {
        $projects = ProjectConfigCache::fromApiResponse($rawProjects);
    } catch (\InvalidArgumentException $e) {
        $logger->error('Synchronization failure: invalid project configuration received from Hub — ' . $e->getMessage());

        return ['projects' => $resolver->resolve($legacyProjects), 'config_version' => null, 'synced' => false];
    }

    try {
        $cache->save($projects);
        $logger->info("Cache updated at {$cache->path()}");
    } catch (\Throwable $e) {
        // A cache write failure doesn't invalidate this cycle's freshly
        // synchronized config — only the *next* Hub-unavailable fallback
        // loses this snapshot. Logged, not fatal.
        $logger->warn('Could not update local project cache: ' . $e->getMessage());
    }

    // A successful sync that legitimately returns zero projects must
    // never be confused with a Hub-unreachable failure — this is the
    // Hub telling us, correctly, "you have no Local Project Mappings
    // yet." Distinguished from every failure branch above, which never
    // reach this line.
    if ($projects === []) {
        $logger->warn('Hub reachable and synchronized successfully, but this agent has zero assigned projects — no Local Project Mappings exist for it yet. Create one in the Hub (Local Agents -> Project mappings) if you expected projects to sync here.');
    } else {
        $logger->info('Configuration synchronized: ' . count($projects) . ' project(s) from Hub.');
    }

    return ['projects' => $projects, 'config_version' => $response['body']['config_version'] ?? null, 'synced' => true];
}

/**
 * @return array{project_config_version: string|null}
 */

/**
 * One local, signed heartbeat; no job services, synchronization or retries.
 * The optional transport is used by isolated tests.
 */
function sendHeartbeatOnly(array $config, ?callable $transport = null): array
{
    $url = parse_url((string) ($config['hub_url'] ?? ''));
    if (!is_array($url)) {
        throw new \RuntimeException('local_hub_required');
    }
    $host = $url['host'] ?? '';
    $port = $url['port'] ?? 80;
    $basePath = $url['path'] ?? '';
    $allowed = ($host === 'deployment-system.test' && $port === 80 && $basePath === '/service/public')
        || (in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)
            && $port === 8000 && in_array($basePath, ['', '/'], true));
    if (($url['scheme'] ?? '') !== 'http' || !$allowed
        || array_key_exists('user', $url) || array_key_exists('pass', $url)
        || array_key_exists('query', $url) || array_key_exists('fragment', $url)) {
        throw new \RuntimeException('local_hub_required');
    }
    $projects = is_array($config['projects'] ?? null) ? $config['projects'] : [];
    $project = $projects === [] ? null : reset($projects);
    $root = $config['release_root'] ?? $project['release_root'] ?? null;
    $deployment = $project['deployment_id'] ?? $project['mapping_id'] ?? null;
    $release = $project['release_id'] ?? $project['project_id'] ?? null;
    if (!is_array($project) || !is_string($root) || $root === ''
        || $deployment === null || $release === null || empty($config['local_agent_id'])
        || empty($config['agent_token']) || empty($config['signing_secret'])) {
        throw new \RuntimeException('runtime_metadata_unavailable');
    }
    $collector = new RuntimeSnapshotCollector($root, (string) $deployment,
        (string) array_key_first($projects), (string) ($config['environment'] ?? 'local'),
        (string) $release, (string) $config['local_agent_id'], LOCAL_AGENT_VERSION);
    $snapshot = $collector->collect();
    $payload = ['agent_version' => LOCAL_AGENT_VERSION, 'runtime_snapshot' => $snapshot];
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $path = '/api/local-agent/heartbeat';
    $timestamp = (string) time();
    $nonce = Security::nonce();
    $signature = Security::sign('POST', $path, $timestamp, $nonce, $body, $config['signing_secret']);
    $headers = ['Authorization: Bearer ' . $config['agent_token'],
        'X-Deployment-Local-Agent-Id: ' . $config['local_agent_id'],
        'X-Deployment-Timestamp: ' . $timestamp, 'X-Deployment-Nonce: ' . $nonce,
        'X-Deployment-Signature: ' . $signature, 'Content-Type: application/json', 'Accept: application/json'];
    $endpoint = rtrim($config['hub_url'], '/') . $path;
    if ($transport !== null) {
        $response = $transport($endpoint, $headers, $body);
    } else {
        $handle = curl_init($endpoint);
        curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => $host === 'deployment-system.test'
                ? ['deployment-system.test:80:127.0.0.1'] : [],
            CURLOPT_TIMEOUT => max(1, (int) ($config['request_timeout_seconds'] ?? 15)),
            CURLOPT_CONNECTTIMEOUT => 5]);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($raw === false) { throw new \RuntimeException('local_transport_failure'); }
        $response = ['status' => $status, 'body' => json_decode($raw, true)];
    }
    $status = (int) ($response['status'] ?? 0);
    $accepted = $status === 200 && ($response['body']['status'] ?? null) === 'ok';
    return ['mode' => 'heartbeat-only', 'pid' => getmypid(), 'http_status' => $status,
        'hmac_signed' => true, 'hmac_verified' => $accepted,
        'runtime_snapshot_status' => $response['body']['runtime_snapshot_status'] ?? null];
}

function sendHeartbeat(Client $client, Logger $logger, array $projectStates = [], array $config = [], array $projects = []): array
{
    $runtimeSnapshot = null;

    // Collect runtime snapshot from the first project that has a release_root configured
    // Local Agent typically doesn't have release_root (that's a Server Agent concept),
    // but we include the collector for contract consistency — it will return
    // snapshot_status = incomplete when release_root is not available.
    if ($config !== [] && $projects !== []) {
        $firstProject = array_values($projects)[0] ?? null;
        if ($firstProject !== null) {
            $releaseRoot = $config['release_root'] ?? $firstProject['release_root'] ?? null;
            $deploymentId = $firstProject['deployment_id'] ?? $firstProject['mapping_id'] ?? null;
            $projectKey = array_keys($projects)[0] ?? null;
            $environment = $config['environment'] ?? 'local';
            $releaseId = $firstProject['release_id'] ?? $firstProject['project_id'] ?? null;
            $agentId = $config['local_agent_id'] ?? null;
            $agentVersion = LOCAL_AGENT_VERSION;

            if ($releaseRoot !== null && $deploymentId !== null && $projectKey !== null && $releaseId !== null && $agentId !== null) {
                $collector = new RuntimeSnapshotCollector(
                    releaseRoot: $releaseRoot,
                    deploymentId: (string) $deploymentId,
                    projectKey: $projectKey,
                    environment: $environment,
                    releaseId: (string) $releaseId,
                    agentId: (string) $agentId,
                    agentVersion: $agentVersion,
                );
                $runtimeSnapshot = $collector->collect();
            }
        }
    }

    try {
        $payload = [
            'hostname' => gethostname() ?: null,
            'operating_system' => PHP_OS_FAMILY,
            'agent_version' => LOCAL_AGENT_VERSION,
            'capabilities' => ['git' => true, 'php' => PHP_VERSION, 'laravel_release_manifest' => true, 'assigned_artifact_publish_job_id' => true, 'linux_self_upgrade' => PHP_OS_FAMILY === 'Linux', 'server_agent_package_build' => true],
            'project_states' => $projectStates,
        ];

        if ($runtimeSnapshot !== null) {
            $payload['runtime_snapshot'] = $runtimeSnapshot;
        }

        $response = $client->request('POST', '/api/local-agent/heartbeat', $payload);

        $latestVersion = $response['body']['latest_version'] ?? null;
        if ($latestVersion !== null && version_compare(LOCAL_AGENT_VERSION, (string) $latestVersion, '<')) {
            $hint = PHP_OS_FAMILY === 'Linux' ? 'request the official Hub upgrade action' : 'run upgrade.ps1 from the deployment-local-agent package';
            $logger->warn("Update available: v{$latestVersion} (running v" . LOCAL_AGENT_VERSION . ") — {$hint}.");
        }

        return ['project_config_version' => $response['body']['project_config_version'] ?? null];
    } catch (\Throwable $e) {
        $logger->warn('Heartbeat failed: ' . $e->getMessage());

        return ['project_config_version' => null];
    }
}

/**
 * Root-cause fix (v1.4.1): reads an optional argv-array config key
 * (composer_command / npm_command) and validates it strictly before it
 * ever reaches proc_open() — every element must be a non-empty string,
 * since this is passed as an argv array (never a shell string), a
 * malformed entry cannot cause command injection, only a process that
 * fails to start with a clear error. Missing entirely (`not defined`)
 * falls back to $default, preserving the previous, PATH-dependent
 * behavior for every agent that never needed this.
 *
 * @param array<string, mixed> $config
 * @param array<int, string> $default
 * @return array<int, string>
 */
function resolveCommandArrayConfig(array $config, string $key, array $default): array
{
    if (!array_key_exists($key, $config)) {
        return $default;
    }

    $value = $config[$key];

    if (!is_array($value) || $value === []) {
        fwrite(STDERR, "config.php: '{$key}' must be a non-empty array of strings (an argv list, e.g. ['composer'] or ['C:\\\\path\\\\to\\\\php.exe', 'C:\\\\path\\\\to\\\\composer.phar']) — got " . get_debug_type($value) . ". Refusing to start.\n");
        exit(1);
    }

    foreach ($value as $part) {
        if (!is_string($part) || $part === '') {
            fwrite(STDERR, "config.php: '{$key}' must contain only non-empty strings — every element is one argv entry, not a shell command line. Refusing to start.\n");
            exit(1);
        }
    }

    return array_values($value);
}

/**
 * Optional — only meaningful when composer_command points at a bare
 * `*.phar` with no interpreter in front of it (see LocalBuildRunner's own
 * docblock). Absent or blank is valid and simply disables that one
 * fallback.
 *
 * @param array<string, mixed> $config
 */
function resolvePhpBinaryConfig(array $config): ?string
{
    if (!array_key_exists('php_binary', $config)) {
        return null;
    }

    $value = $config['php_binary'];

    if (!is_string($value) || $value === '') {
        fwrite(STDERR, "config.php: 'php_binary', when present, must be a non-empty string (path to a php executable). Refusing to start.\n");
        exit(1);
    }

    return $value;
}

/**
 * @param array<int, string> $args
 */
function installCommand(array $args, string $configPath): void
{
    $options = ['hub' => null, 'id' => null, 'token' => null, 'name' => null];
    foreach ($args as $arg) {
        foreach (array_keys($options) as $key) {
            if (str_starts_with($arg, "--{$key}=")) {
                $options[$key] = substr($arg, strlen("--{$key}="));
            }
        }
    }

    if ($options['hub'] === null || $options['id'] === null || $options['token'] === null) {
        fwrite(STDERR, "Usage: php agent.php install --hub=https://hub.example.test --id=<registration_id> --token=<registration_token> [--name=my-laptop]\n");
        exit(1);
    }

    $hostname = gethostname() ?: 'unknown-host';
    $name = $options['name'] ?? $hostname;
    $body = [
        'name' => $name,
        'hostname' => $hostname,
        'operating_system' => PHP_OS_FAMILY,
        'capabilities' => ['git' => true, 'php' => PHP_VERSION, 'laravel_release_manifest' => true, 'assigned_artifact_publish_job_id' => true, 'linux_self_upgrade' => PHP_OS_FAMILY === 'Linux', 'server_agent_package_build' => true],
    ];
    $bodyJson = json_encode($body, JSON_THROW_ON_ERROR);

    $method = 'POST';
    $path = '/api/local-agent/register';
    $timestamp = (string) time();
    $nonce = Security::nonce();
    $signature = Security::sign($method, $path, $timestamp, $nonce, $bodyJson, $options['token']);

    $ch = curl_init(rtrim($options['hub'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_POSTFIELDS => $bodyJson,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Deployment-Local-Registration-Id: ' . $options['id'],
            'X-Deployment-Local-Registration-Timestamp: ' . $timestamp,
            'X-Deployment-Local-Registration-Nonce: ' . $nonce,
            'X-Deployment-Local-Registration-Signature: ' . $signature,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        fwrite(STDERR, "Registration request failed: {$error}\n");
        exit(1);
    }

    if ($status !== 200) {
        fwrite(STDERR, "Registration rejected by Hub (HTTP {$status}): {$response}\n");
        exit(1);
    }

    $configContent = "<?php\n\nreturn [\n"
        . "    'hub_url' => " . var_export(rtrim($options['hub'], '/'), true) . ",\n"
        . "    'local_agent_id' => " . var_export($options['id'], true) . ",\n"
        . "    'agent_token' => 'CHANGE_ME_AGENT_TOKEN',\n"
        . "    'signing_secret' => 'CHANGE_ME_SIGNING_SECRET',\n"
        . "    'poll_interval_seconds' => 15,\n"
        . "    'request_timeout_seconds' => 30,\n"
        . "    'projects' => [],\n"
        . "    'log_dir' => __DIR__ . '/storage/logs',\n"
        . "];\n";

    file_put_contents($configPath, $configContent);
    @chmod($configPath, 0600);

    echo "ثبت‌نام انجام شد — این کارگزار منتظر تایید ادمین در پنل است.\n";
    echo "config.php در " . $configPath . " ساخته شد.\n";
    echo "پس از تایید در پنل، مقادیر agent_token و signing_secret نمایش‌داده‌شده را در همین فایل جایگزین کنید، سپس یک نگاشت پروژه (projects) اضافه کنید و «php agent.php» را اجرا کنید.\n";
}
