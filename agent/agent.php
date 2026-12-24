<?php

declare(strict_types=1);

/**
 * Deployment Agent
 *
 * Runs ON the target production server. Polls the Deployment Service over
 * outbound HTTPS only — the service never opens a connection to this
 * server, so no inbound port and no public SSH are required.
 *
 * Usage:
 *   php agent.php            # run continuously (intended for systemd, see install/)
 *   php agent.php --once     # poll a single time and exit (intended for cron)
 */

require __DIR__ . '/lib/Signer.php';
require __DIR__ . '/lib/Logger.php';
require __DIR__ . '/lib/Client.php';
require __DIR__ . '/lib/Executor.php';
require __DIR__ . '/lib/JobVerifier.php';
require __DIR__ . '/lib/RemoteUrlSanitizer.php';
require __DIR__ . '/lib/WorkspaceScanner.php';
require __DIR__ . '/lib/OperationRegistry.php';
require __DIR__ . '/lib/HealthCollector.php';
require __DIR__ . '/lib/ShellPlaceholders.php';
require __DIR__ . '/lib/ServiceAllowlist.php';
require __DIR__ . '/lib/ReleaseManager.php';
require __DIR__ . '/lib/ServerAgentRuntimeSnapshotCollector.php';
require __DIR__ . '/lib/RecipeStepRunner.php';
require __DIR__ . '/lib/HttpHealthCheckRunner.php';
require __DIR__ . '/lib/ArtifactManager.php';
require __DIR__ . '/lib/ReleaseValidator.php';
require __DIR__ . '/lib/PipelineExecutor.php';
require __DIR__ . '/lib/ProductionPathGuard.php';
require __DIR__ . '/lib/SelfUpgradeManager.php';
require __DIR__ . '/lib/ArtifactFileManifest.php';
require __DIR__ . '/lib/SafeFilesystem.php';

use DeploymentAgent\ArtifactManager;
use DeploymentAgent\SelfUpgradeManager;
use DeploymentAgent\Client;
use DeploymentAgent\Executor;
use DeploymentAgent\HealthCollector;
use DeploymentAgent\JobVerifier;
use DeploymentAgent\Logger;
use DeploymentAgent\OperationRegistry;
use DeploymentAgent\PipelineExecutor;
use DeploymentAgent\ProductionPathGuard;
use DeploymentAgent\RecipeStepRunner;
use DeploymentAgent\ReleaseManager;
use DeploymentAgent\ServerAgentRuntimeSnapshotCollector;
use DeploymentAgent\ShellPlaceholders;
use DeploymentAgent\WorkspaceScanner;

/**
 * Reported to the Deployment Service on every heartbeat so the dashboard
 * can flag servers running an outdated agent. Bump this when agent.php or
 * lib/* changes in a way that matters operationally.
 */
const AGENT_VERSION = '1.4.3';

$configPath = __DIR__ . '/config.php';

if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config.php. Copy config.example.php to config.php and fill in real values.\n");
    exit(1);
}

$config = require $configPath;

// Legacy-config compatibility for official in-place upgrades: config.php is
// preserved untouched by install/upgrade-runtime.sh, so a predecessor
// Local-Agent config uses `hub_url` where the canonical key is
// `service_base_url`, and has no `default_step_timeout_seconds`. Canonical
// keys always win when both exist (`??=` never overwrites a present value).
$config['service_base_url'] ??= $config['hub_url'] ?? null;
$config['default_step_timeout_seconds'] ??= 900; // mirrors config.example.php's documented default

if (!is_string($config['service_base_url']) || $config['service_base_url'] === '') {
    fwrite(STDERR, "config.php requires service_base_url (the Deployment Hub URL); legacy hub_url is honored as an upgrade fallback.\n");
    exit(1);
}

$logger = new Logger($config['log_dir']);

// Identity resolution: `agent_id` is the canonical approved-Agent public_id.
// An official in-place upgrade preserves config.php untouched
// (install/upgrade-runtime.sh), so a legacy config that still holds a
// pre-Agent identity key must keep booting: fall back to the legacy
// Server-agent key `server_id`, then the legacy Local-Agent key
// `local_agent_id`. These are upgrade-compatibility fallbacks only — the
// operator should rotate config.php to `agent_id` at the next opportunity.
$agentIdentity = $config['agent_id']
    ?? $config['server_id']
    ?? $config['local_agent_id']
    ?? null;
if (!is_string($agentIdentity) || $agentIdentity === '') {
    fwrite(STDERR, "config.php requires agent_id (the approved Agent public_id); legacy server_id/local_agent_id are honored only as upgrade fallbacks.\n");
    exit(1);
}
$client = new Client(
    baseUrl: $config['service_base_url'],
    serverId: $agentIdentity,
    agentToken: $config['agent_token'],
    signingSecret: $config['signing_secret'],
    timeoutSeconds: $config['request_timeout_seconds'],
    logger: $logger,
);

$executor = new Executor();
$recipeRunner = new RecipeStepRunner($executor, $client, $logger, new ReleaseManager());
$artifactManager = new ArtifactManager($client, null, $logger);
$pipelineExecutor = new PipelineExecutor($client, $executor, $artifactManager, $logger);
$runOnce = in_array('--once', $argv, true);

$logger->info('Deployment agent starting' . ($runOnce ? ' (single poll)' : ' (continuous)'));

do {
    try {
        pollAndExecute($client, $recipeRunner, $pipelineExecutor, $config, $logger);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during poll cycle: ' . $e->getMessage());
    }

    // Phase 4-H: strictly opt-in — absent (or empty) workspace_root means
    // this exact branch never runs, so an unconfigured (even upgraded)
    // agent behaves byte-for-byte like the pre-4-H agent. Kept as its own
    // try/catch and its own poll so a Discovery failure can never affect
    // the deployment-job poll above.
    if (!empty($config['workspace_root'])) {
        try {
            pollAndExecuteDiscovery($client, $config, $logger);
        } catch (\Throwable $e) {
            $logger->error('Unhandled error during discovery poll cycle: ' . $e->getMessage());
        }
    }

    // Phase 4-K: always polled, same as the deployment job poll above —
    // unlike Discovery (which reads broadly across a whole workspace and
    // so is opt-in), an operation only ever executes a fixed,
    // registry-defined command, and only when an authenticated Admin/
    // Operator explicitly queued it from the Hub. This is not a new trust
    // boundary: an approved Agent can already execute arbitrary pipeline
    // commands from a Project's own `pipeline` column for every
    // deployment — the Operations registry is a strictly narrower,
    // pre-approved subset of that same existing capability. Kept as its
    // own try/catch so a failure here can never affect deployment polling.
    try {
        pollAndExecuteOperation($client, $executor, $config, $logger);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during operation poll cycle: ' . $e->getMessage());
    }

    // Root-cause fix (Deployment #184 — no channel from the Hub to this
    // runtime at all): this Server Agent's own exact-commit self-upgrade
    // poll — see SelfUpgradeManager and ServerAgentControlJobController
    // on the Hub side. Kept as its own try/catch, same as every other
    // independent poll cycle above; a successful upgrade never returns
    // from this call (the restart helper tears down this very process).
    try {
        pollAndExecuteSelfUpgrade($client, $executor, $logger, __DIR__);
    } catch (\Throwable $e) {
        $logger->error('Unhandled error during self-upgrade poll cycle: ' . $e->getMessage());
    }

    if (!$runOnce) {
        sleep($config['poll_interval_seconds']);
    }
} while (!$runOnce);

function pollAndExecute(Client $client, RecipeStepRunner $recipeRunner, PipelineExecutor $pipelineExecutor, array $config, Logger $logger): void
{
    sendHeartbeat($client, $logger, $config);

    $response = $client->request('GET', '/api/agent/jobs/next');

    if ($response['status'] !== 200) {
        $msg = trim((string) ($response['body']['message'] ?? ''));
        $logger->warn("Poll returned HTTP {$response['status']}" . ($msg !== '' ? ": {$msg}" : ''));

        return;
    }

    $job = $response['body']['job'] ?? null;

    if ($job === null) {
        return; // nothing queued
    }

    $signature = $response['body']['signature'] ?? '';

    if (!JobVerifier::verify($job, $signature, $config['signing_secret'])) {
        $logger->error("Job {$job['id']} failed payload signature verification — refusing to execute.");
        $client->request('POST', "/api/agent/jobs/{$job['id']}/status", [
            'status' => 'failed',
            'message' => 'Agent rejected job: invalid payload signature',
        ]);

        return;
    }

    $projectKey = $job['project_key'];
    $projectConfig = $config['projects'][$projectKey] ?? null;

    if ($projectConfig === null) {
        $logger->error("Job {$job['id']} references unknown project_key '{$projectKey}' — no local config for it.");
        $client->request('POST', "/api/agent/jobs/{$job['id']}/status", [
            'status' => 'failed',
            'message' => "Unknown project_key '{$projectKey}' on this agent",
        ]);

        return;
    }

    $productionPath = (string) ($projectConfig['working_directory'] ?? '');
    if (
        ProductionPathGuard::isProductionLike($productionPath)
        && ($job['action'] ?? 'deploy') === 'deploy'
        && empty($job['artifact'])
    ) {
        $message = "Production target '{$productionPath}' accepts deployment artifacts only; server-side Git/build deployment is forbidden.";
        $logger->error("Job {$job['id']}: {$message}");
        $client->request('POST', "/api/agent/jobs/{$job['id']}/status", [
            'status' => 'failed',
            'message' => $message,
            'failure_code' => 'artifact_required_missing',
        ]);

        return;
    }

    // Root-cause fix (sandogh-family-fund incomplete deploys): a recipe
    // takes over the entire job — its own typed steps replace this
    // function's flat pipeline loop below, including its own status/log
    // reporting, atomic release activation, and automatic rollback on a
    // post-activation failure. A project with no recipe (every project
    // that existed before this feature, or one still using the simple
    // pipeline form) never reaches this branch — deployment_recipe is
    // null/absent and behavior is unchanged, byte for byte.
    if (!empty($job['deployment_recipe'])) {
        $logger->info("Starting recipe job {$job['id']} ({$job['action']}) for {$projectKey} @ {$job['commit_hash']}" . (($job['recipe_rollback'] ?? false) ? ' [rollback]' : ''));
        $recipeRunner->run($job, $projectConfig);

        return;
    }

    // Root-cause fix (production has no access to repo.packagist.org,
    // api.github.com, or the npm registry): the legacy flat `pipeline`
    // loop — including artifact download/verify/extract/activation and
    // skip_when_artifact handling — lives in PipelineExecutor now, a
    // behavior-preserving extraction (not a rewrite) that makes this
    // logic directly testable. See its own docblock for the exact
    // artifact/skip/failure-stop semantics.
    $pipelineExecutor->execute($job, $projectConfig, (int) $config['default_step_timeout_seconds']);
}

/**
 * Phase 4-H: same signed channel, same 'agent.signed' auth, same Client —
 * no new protocol. Only reports structured metadata (WorkspaceScanner's
 * output); never uploads a file or a secret.
 */
function pollAndExecuteDiscovery(Client $client, array $config, Logger $logger): void
{
    $response = $client->request('GET', '/api/agent/discovery-jobs/next');

    if ($response['status'] !== 200) {
        $msg = trim((string) ($response['body']['message'] ?? ''));
        $logger->warn("Discovery poll returned HTTP {$response['status']}" . ($msg !== '' ? ": {$msg}" : ''));

        return;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return; // nothing queued
    }

    $logger->info("Starting discovery job {$job['id']} for workspace {$job['workspace_path']}");

    try {
        $scanner = new WorkspaceScanner();
        $projects = $scanner->scan($job['workspace_path']);

        $client->request('POST', "/api/agent/discovery-jobs/{$job['id']}/report", [
            'status' => 'succeeded',
            'projects' => $projects,
        ]);

        $logger->info("Discovery job {$job['id']} finished: succeeded (" . count($projects) . ' project(s) found)');
    } catch (\Throwable $e) {
        $client->request('POST', "/api/agent/discovery-jobs/{$job['id']}/report", [
            'status' => 'failed',
            'error_message' => $e->getMessage(),
        ]);

        $logger->error("Discovery job {$job['id']} failed: " . $e->getMessage());
    }
}

/**
 * Phase 4-K: same signed channel, same 'agent.signed' auth, same Client —
 * no new protocol. Only ever receives an `operation_type` key (never a
 * raw command), validated against this agent's own OperationRegistry
 * before anything is executed — Task 4/12's "never trust a command
 * string off the network" rule enforced independently on this side too,
 * not just by the Hub.
 */
function pollAndExecuteOperation(Client $client, Executor $executor, array $config, Logger $logger): void
{
    $response = $client->request('GET', '/api/agent/operation-jobs/next');

    if ($response['status'] !== 200) {
        $msg = trim((string) ($response['body']['message'] ?? ''));
        $logger->warn("Operation poll returned HTTP {$response['status']}" . ($msg !== '' ? ": {$msg}" : ''));

        return;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return; // nothing queued
    }

    $operationType = $job['operation_type'];
    $reportPath = "/api/agent/operation-jobs/{$job['id']}/report";

    if (!OperationRegistry::isAllowed($operationType)) {
        $logger->error("Operation job {$job['id']} references unknown operation_type '{$operationType}' — refusing to execute.");
        $client->request('POST', $reportPath, [
            'status' => 'failed',
            'error_message' => "Unknown operation_type '{$operationType}' — not in this agent's allowed operations registry.",
        ]);

        return;
    }

    $workingDirectory = sys_get_temp_dir();
    $phpBinary = 'php';
    $projectKey = null;

    if (OperationRegistry::requiresProject($operationType)) {
        $projectKey = $job['project_key'] ?? null;
        $projectConfig = $projectKey !== null ? ($config['projects'][$projectKey] ?? null) : null;

        if ($projectConfig === null) {
            $logger->error("Operation job {$job['id']} ('{$operationType}') needs a project, but project_key '{$projectKey}' is unknown on this agent.");
            $client->request('POST', $reportPath, [
                'status' => 'failed',
                'error_message' => "Unknown or missing project_key '{$projectKey}' on this agent for operation '{$operationType}'.",
            ]);

            return;
        }

        $workingDirectory = $projectConfig['working_directory'];
        $phpBinary = $projectConfig['php_binary'] ?? 'php';
    }

    $command = strtr(OperationRegistry::commandFor($operationType), ShellPlaceholders::escape([
        '{working_directory}' => $workingDirectory,
        '{php_binary}' => $phpBinary,
    ]));

    // Unlike the deployment job flow, there is no separate "status:
    // running" call here — claimNext() (server-side) already flipped the
    // job to running the instant this poll claimed it, so there's nothing
    // left to report until the command actually finishes.
    $logger->info("Starting operation job {$job['id']} ({$operationType}): {$command}");

    $timeout = $config['default_step_timeout_seconds'];
    $result = $executor->run($command, $workingDirectory, $timeout);

    if (
        $result['exitCode'] === 0
        && !$result['timedOut']
        && OperationRegistry::requiresRuntimePermissionsAfter($operationType)
    ) {
        // Keep the privilege boundary identical to deployment pipelines:
        // a literal argv call to the root-owned helper, with the project key
        // already resolved from this Agent's local configuration.
        $logger->info("Operation job {$job['id']}: normalizing runtime permissions after config cache.");
        $permissionsResult = $executor->runArgv(
            ['sudo', '-n', '/usr/local/sbin/deployment-runtime-permissions', (string) $projectKey],
            $workingDirectory,
            $timeout,
        );
        $result = [
            'exitCode' => $permissionsResult['exitCode'],
            'output' => rtrim($result['output']) . "\n" . $permissionsResult['output'],
            'timedOut' => $permissionsResult['timedOut'],
            'durationMs' => $result['durationMs'] + $permissionsResult['durationMs'],
        ];
    }

    $output = mb_substr($result['output'], -50000);

    if ($result['exitCode'] !== 0 || $result['timedOut']) {
        $client->request('POST', $reportPath, [
            'status' => 'failed',
            'output' => $output,
            'error_message' => $result['timedOut']
                ? "Operation exceeded {$timeout}s timeout and was terminated."
                : "Operation exited with code {$result['exitCode']}.",
        ]);
        $logger->error("Operation job {$job['id']} failed (exit {$result['exitCode']}).");

        return;
    }

    $client->request('POST', $reportPath, ['status' => 'succeeded', 'output' => $output]);
    $logger->info("Operation job {$job['id']} finished: succeeded");
}

/**
 * Root-cause fix (Deployment #184): this Server Agent's own exact-commit
 * self-upgrade — see SelfUpgradeManager's own docblock for the full
 * download/verify/stage/activate/restart contract. $installDir is this
 * running script's own directory, so the upgrade always targets exactly
 * the runtime currently executing it — never a path supplied by the Hub.
 */
function pollAndExecuteSelfUpgrade(Client $client, Executor $executor, Logger $logger, string $installDir): void
{
    $response = $client->request('GET', '/api/agent/control-jobs/next');

    if ($response['status'] !== 200) {
        $msg = trim((string) ($response['body']['message'] ?? ''));
        $logger->warn("Self-upgrade poll returned HTTP {$response['status']}" . ($msg !== '' ? ": {$msg}" : ''));

        return;
    }

    $job = $response['body']['job'] ?? null;
    if ($job === null) {
        return; // nothing queued
    }

    $reportPath = "/api/agent/control-jobs/{$job['id']}/report";

    try {
        $logger->info("Control job {$job['id']}: applying official Server Agent self-upgrade to {$job['target_version']}");
        $result = (new SelfUpgradeManager($client, $executor, $logger))->upgrade(
            $job,
            $installDir,
            PHP_BINARY,
            function (array $evidence) use ($client, $reportPath, $job): void {
                $startReport = $client->request('POST', $reportPath, [
                    'status' => 'started',
                    'output' => "Exact-commit Server Agent upgrade to {$job['target_version']} validated; activation is starting.",
                    'source_commit' => $evidence['source_commit'],
                    'package_hash' => $evidence['package_hash'],
                ]);
                if ($startReport['status'] !== 200) {
                    throw new \RuntimeException("Hub rejected the upgrade start report with HTTP {$startReport['status']}.");
                }
            },
        );
        $logger->info("Control job {$job['id']}: upgrade activated from {$result['old_version']} to {$result['new_version']}; restart helper invoked.");
    } catch (\Throwable $e) {
        $logger->error("Control job {$job['id']} failed: " . $e->getMessage());
        $client->request('POST', $reportPath, ['status' => 'failed', 'error_message' => $e->getMessage()]);
    }
}

/**
 * Failure here must never block job polling — a heartbeat hiccup is not a
 * reason to stop deploying.
 */
function sendHeartbeat(Client $client, Logger $logger, array $config): void
{
    try {
        // Phase 4-K Task 11: same existing heartbeat call, three new
        // optional fields — a legacy Hub (pre-4-K) simply ignores unknown
        // JSON keys, and an old agent binary never sends them at all, so
        // neither side needs to change behavior for the other to keep
        // working.
        $health = (new HealthCollector())->collect();

        $payload = array_merge(
            ['agent_version' => AGENT_VERSION],
            // Phase: Laravel Release Completeness — the new fail-closed
            // pre-activation release gate (ReleaseValidator) is enforced by
            // exactly this agent build, so its capability is declared here
            // for the Hub to gate artifact dispatch on.
            ['capabilities' => ['laravel_release_validation' => true]],
            $health,
        );

        // Phase 3B: runtime snapshot. Collected from the first configured
        // project that has a working_directory, mirroring the Local Agent's
        // RuntimeSnapshotCollector contract (sentinel.runtime.v1). Best-effort:
        // any failure degrades to snapshot_status=incomplete, never a fatal
        // error, and never reads .env or any secret-shaped file.
        // $config must be passed in explicitly: it is a file-scope variable
        // and invisible here, so a `$config ?? []` fallback silently
        // collected nothing and no heartbeat ever carried a snapshot.
        //
        // Only a complete snapshot is attached: the Hub answers any
        // parseable-but-unstorable snapshot (incomplete, stale) with 409
        // before it runs self-upgrade heartbeat verification, so sending
        // an incomplete one would turn a healthy heartbeat into a failure
        // while carrying no usable evidence.
        $runtimeSnapshot = collectServerRuntimeSnapshot($config);
        if (($runtimeSnapshot['snapshot_status'] ?? null) === 'complete') {
            $payload['runtime_snapshot'] = $runtimeSnapshot;
        }

        $client->request('POST', '/api/agent/heartbeat', $payload);
    } catch (\Throwable $e) {
        $logger->warn('Heartbeat failed: ' . $e->getMessage());
    }
}

/**
 * Collect a runtime snapshot for the Server Agent from the first
 * configured project that has a working_directory. Returns null when
 * no project is configured (legacy install) — the heartbeat is then
 * sent without a runtime_snapshot field, which the Hub treats as a
 * legacy heartbeat.
 *
 * @param array<string, mixed> $config
 * @return array<string, mixed>|null
 */
function collectServerRuntimeSnapshot(array $config): ?array
{
    $projects = $config['projects'] ?? null;
    if (! is_array($projects) || $projects === []) {
        return null;
    }

    $releaseManager = new ReleaseManager();
    
    // File observation config (feature-flagged, disabled by default)
    $fileObservationConfig = [
        'enabled' => ($config['sentinel_file_observation'] ?? false) === true,
        'max_files' => $config['sentinel_file_observation_max_files'] ?? 10000,
        'max_total_bytes' => $config['sentinel_file_observation_max_total_bytes'] ?? 500 * 1024 * 1024,
        'max_execution_seconds' => $config['sentinel_file_observation_max_execution_seconds'] ?? 30,
    ];

    $collector = new ServerAgentRuntimeSnapshotCollector($releaseManager, $fileObservationConfig);

    foreach ($projects as $projectKey => $projectConfig) {
        if (! is_array($projectConfig)) {
            continue;
        }

        $workingDirectory = $projectConfig['working_directory'] ?? null;
        if (! is_string($workingDirectory) || $workingDirectory === '' || ! is_dir($workingDirectory)) {
            continue;
        }

        $deploymentId = (string) ($config['agent_id'] ?? $projectConfig['deployment_id'] ?? $projectKey);
        $environment = (string) ($config['environment'] ?? $projectConfig['environment'] ?? 'production');
        $releaseId = (string) ($projectConfig['release_id'] ?? $deploymentId);
        $agentId = (string) ($config['agent_id'] ?? $deploymentId);
        $agentVersion = AGENT_VERSION;

        return $collector->collect(
            $projectConfig,
            $deploymentId,
            (string) $projectKey,
            $environment,
            $releaseId,
            $agentId,
            $agentVersion,
        );
    }

    return null;
}
