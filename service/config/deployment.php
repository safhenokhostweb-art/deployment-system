<?php

return [

    /*
    | Sentinel outbound health probe
    |
    | Disabled with empty destination policy until an owner approves the
    | production egress destinations, schemes, and ports. Do not populate
    | an allowlist from project-controlled settings.
    */
    'sentinel_health_probe' => [
        'enabled' => env('SENTINEL_HEALTH_PROBE_ENABLED', false),
        'allowed_hosts' => [],
        'allowed_schemes' => [],
        'allowed_ports' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent liveness
    |--------------------------------------------------------------------------
    |
    | A server is considered offline once its last authenticated call (poll,
    | heartbeat, log, or status update) is older than this many seconds.
    | Should comfortably exceed the agent's poll_interval_seconds so a
    | single slow cycle doesn't flip a healthy server to "offline".
    |
    */
    'server_offline_threshold_seconds' => (int) env('DEPLOYMENT_SERVER_OFFLINE_THRESHOLD_SECONDS', 90),

    /*
    |--------------------------------------------------------------------------
    | Stalled deployment detection
    |--------------------------------------------------------------------------
    |
    | A deployment stuck in "running" with no reported activity (no log
    | line, no status update) for this many minutes is assumed to belong to
    | an agent that crashed or lost connectivity mid-job, and is marked
    | failed by the deployments:detect-stalled scheduled command.
    |
    */
    'stalled_deployment_timeout_minutes' => (int) env('DEPLOYMENT_STALLED_TIMEOUT_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Replay-protection nonce retention
    |--------------------------------------------------------------------------
    |
    | Nonces only need to be kept as long as the request-signing timestamp
    | window (see VerifyAgentRequestSignature::MAX_CLOCK_SKEW_SECONDS, 300s)
    | could still accept them. This is set well above that window purely as
    | a safety margin, and pruned by the agent-nonces:prune command so the
    | table doesn't grow without bound.
    |
    */
    'nonce_retention_hours' => (int) env('DEPLOYMENT_NONCE_RETENTION_HOURS', 2),

    /*
    |--------------------------------------------------------------------------
    | Log & audit retention
    |--------------------------------------------------------------------------
    |
    | deployment-system:prune-logs (daily) purges the *output* of old,
    | finished deployment log entries — the step name, exit code, and
    | duration are kept for history, only the potentially large/sensitive
    | raw command output is dropped. Audit log entries are kept far longer
    | by default since they're the compliance/forensic trail.
    |
    */
    'deployment_log_output_retention_days' => (int) env('DEPLOYMENT_LOG_OUTPUT_RETENTION_DAYS', 90),
    'audit_log_retention_days' => (int) env('DEPLOYMENT_AUDIT_LOG_RETENTION_DAYS', 365),

    /*
    |--------------------------------------------------------------------------
    | Agent registration
    |--------------------------------------------------------------------------
    |
    | How long a one-time registration token (issued when an operator starts
    | registering a new agent for a Server) remains valid before it must be
    | reissued. Short by design — see docs/PHASE_3B_AGENT_IDENTITY_AUDIT.md §4.
    |
    */
    'agent_registration_token_ttl_minutes' => (int) env('DEPLOYMENT_AGENT_REGISTRATION_TOKEN_TTL_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | DeploymentTask retry policy (new domain only)
    |--------------------------------------------------------------------------
    |
    | Off by default (max attempts = 1, i.e. no auto-retry) — a deployment
    | pipeline (git reset + migrate + ...) is not guaranteed idempotent, so
    | blindly re-running a half-applied migration could do real harm. Set
    | above 1 to opt in; backoff seconds are consumed in order, then the
    | last value repeats for any further attempt. Legacy (single-target)
    | deployments are entirely unaffected by this — they have no concept
    | of attempts beyond the one AgentJobService already provides.
    |
    */
    'task_max_attempts' => (int) env('DEPLOYMENT_TASK_MAX_ATTEMPTS', 1),
    'task_retry_backoff_seconds' => array_map('intval', explode(',', (string) env('DEPLOYMENT_TASK_RETRY_BACKOFF_SECONDS', '30,120,300'))),

    /*
    |--------------------------------------------------------------------------
    | Auto Mode publish stability window (Phase 5.2)
    |--------------------------------------------------------------------------
    |
    | A LocalChangeDetectionJob on an 'auto' mode mapping is only turned into
    | an auto-approved PublishJob once it has gone this many minutes with no
    | newer report — i.e. the developer appears to have stopped editing.
    | Checked by the publish:auto-publish-stable-changes scheduled command,
    | matching the spec's own "wait ~5 minutes" example.
    |
    */
    'auto_publish_stability_minutes' => (int) env('DEPLOYMENT_AUTO_PUBLISH_STABILITY_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Local Agent version check (Phase 5.3)
    |--------------------------------------------------------------------------
    |
    | Check-and-notify only, never auto-download/replace code (a compromised
    | or MITM'd Hub could otherwise push arbitrary code to every developer
    | machine, and there is no code-signing infrastructure in this project to
    | guard against that). An out-of-date agent just logs it and the
    | developer runs the shipped upgrade.ps1 themselves.
    |
    | Derived from the LOCAL_AGENT_VERSION actually shipped in this release's
    | packaged deployment-local-agent/agent/agent.php — never a separately
    | hand-maintained literal, so a normal release cannot drift from what it
    | ships, and nothing here requires a production .env edit when the
    | Agent's own version bumps. A DEPLOYMENT_LATEST_LOCAL_AGENT_VERSION
    | override remains possible for a genuine emergency but is only honored
    | at or above the shipped version, so a stale override from an old
    | release can never again silently pin the Hub below the version it is
    | actually running — see LocalAgentVersionResolver and
    | tests/Unit/LocalAgentVersionSyncTest.php for the regression guard.
    |
    */
    'latest_local_agent_version' => \App\Support\Deployment\LocalAgentVersionResolver::effective(),

    /*
    |--------------------------------------------------------------------------
    | PublishJob lease (root-cause fix for stuck "running" publishes)
    |--------------------------------------------------------------------------
    |
    | A claimed PublishJob's lease_expires_at is set this many seconds out
    | on claim, then renewed by the agent's own Job heartbeat (a channel
    | distinct from its general online heartbeat — see
    | LocalAgentJobController::heartbeatJob()). Comfortably above the
    | agent's own job_heartbeat_interval_seconds (config.php on the agent
    | side) so one slow-but-alive cycle doesn't expire the lease.
    | publish_lock_ttl_seconds mirrors this for the per-Project publish
    | lock (see Project::isPublishLocked()) with a small safety margin.
    |
    */
    'publish_job_lease_seconds' => (int) env('DEPLOYMENT_PUBLISH_JOB_LEASE_SECONDS', 300),
    'publish_lock_ttl_seconds' => (int) env('DEPLOYMENT_PUBLISH_LOCK_TTL_SECONDS', 360),

    /*
    |--------------------------------------------------------------------------
    | PublishJob hard runtime ceiling
    |--------------------------------------------------------------------------
    |
    | A second, independent safety net on top of the lease above:
    | deployments:recover-stale marks a running PublishJob `timed_out`
    | (not `abandoned`) once it has run longer than this, even if the
    | agent's heartbeats kept arriving on schedule — catching a runaway
    | command the agent's own per-command timeout somehow didn't.
    |
    */
    'publish_job_max_runtime_seconds' => (int) env('DEPLOYMENT_PUBLISH_JOB_MAX_RUNTIME_SECONDS', 1800),

    /*
    |--------------------------------------------------------------------------
    | Publish review TTL (stale awaiting_approval reviews)
    |--------------------------------------------------------------------------
    |
    | A status_check review sitting at `awaiting_approval` is only as good as
    | the evidence it captured (mapping, branch, HEAD, working-tree
    | cleanliness). The approvals guard re-validates that evidence at
    | approval time, and a newer review supersedes older ones — but a review
    | nobody acts on must not stay approvable forever either. This is the
    | ceiling deployments:recover-stale enforces: an awaiting_approval
    | review older than this is finalized as `rejected`
    | (publish_job.review_expired). Deliberately far longer than the
    | running-job lease (publish_job_lease_seconds): a human approval review
    | legitimately stays open far longer than a running git command, but not
    | indefinitely.
    |
    */
    'publish_review_ttl_minutes' => (int) env('DEPLOYMENT_PUBLISH_REVIEW_TTL_MINUTES', 10080),

    /*
    |--------------------------------------------------------------------------
    | Deployment lease (sandogh deployment overhaul, Phase 2)
    |--------------------------------------------------------------------------
    |
    | Mirrors publish_job_lease_seconds/publish_job_max_runtime_seconds above
    | for the separate Deployment/AgentJob domain. A recipe-based deploy
    | legitimately runs far longer than a git publish (npm install, two
    | builds, a migration) — deployment_job_lease_seconds is renewed by the
    | agent's per-step heartbeat tick (see agent/lib/Executor.php), not just
    | on step boundaries, so one slow-but-alive step (a cold-cache `npm ci`)
    | doesn't expire the lease. deployment_job_max_runtime_seconds is the
    | hard ceiling deployments:detect-stalled enforces even if heartbeats
    | kept arriving on schedule; it defaults well above
    | RecipeValidator::DEFAULT_TOTAL_TIMEOUT_SECONDS so a well-behaved
    | recipe's own timeout always fires first, with this as the backstop
    | for a recipe that set an unusually large timeout_seconds of its own.
    |
    */
    'deployment_job_lease_seconds' => (int) env('DEPLOYMENT_JOB_LEASE_SECONDS', 180),
    'deployment_job_max_runtime_seconds' => (int) env('DEPLOYMENT_JOB_MAX_RUNTIME_SECONDS', 10800),

    /*
    |--------------------------------------------------------------------------
    | Artifact-based deployment (customer-site direct-GitHub-dependency removal)
    |--------------------------------------------------------------------------
    |
    | Root cause: the production server (Iran) cannot reach github.com
    | directly (direct connect and SSH on 22/443 both time out after
    | ~135s). The Local Agent — which does have working GitHub access —
    | now builds a `git archive` artifact right after a successful push
    | and uploads it here; the Server Agent downloads it from the Hub
    | instead, a connection it already needs for polling. See
    | ArtifactService and agent/lib/ArtifactManager.php.
    |
    | artifact_retention_count_per_project: how many artifacts (including
    | the newest) ArtifactService::store() keeps per project — enforced
    | immediately on every upload, independent of the scheduled command.
    | artifact_retention_days: how far out expires_at is set at upload
    | time; artifacts:cleanup (scheduled) deletes anything past it.
    |
    */
    'artifact_retention_count_per_project' => (int) env('DEPLOYMENT_ARTIFACT_RETENTION_COUNT', 3),
    'artifact_retention_days' => (int) env('DEPLOYMENT_ARTIFACT_RETENTION_DAYS', 14),
    'artifact_max_size_mb' => (int) env('DEPLOYMENT_ARTIFACT_MAX_SIZE_MB', 500),

    /*
    | Deployed-artifact retention (artifacts:prune-deployed). The two
    | settings above never touch an artifact that a Deployment references,
    | so those used to be kept forever. Per project, the newest N deployed
    | artifacts (ordered by their latest use) keep their bytes, and on top
    | of N the live artifact, its rollback target and anything still
    | in flight are always kept (DeployedArtifactPruner). A pruned artifact
    | loses its file but keeps its row (status "deleted"), so deployment
    | history, checksums and commit identity stay intact.
    | artifact_prune_deployed_auto: run the prune daily with --execute.
    | Off by default; the operator runs the dry run first.
    */
    'artifact_keep_deployed_per_project' => (int) env('DEPLOYMENT_ARTIFACT_KEEP_DEPLOYED', 3),
    'artifact_prune_deployed_auto' => (bool) env('DEPLOYMENT_ARTIFACT_PRUNE_DEPLOYED_AUTO', false),

    // Versioned, Hub-owned allowlist. Build-request callers cannot supply a
    // repository URL or package path; they can only receive this policy.
    //
    // Root-cause fix (Customer Release #74 / Publish Job #256—
    // "Dependency contract must pin every Composer path repository
    // exactly once"): customer-site's committed composer.json declares 7
    // Composer path repositories; this list only ever declared 6, missing
    // modules-extension-sdk. See docs/PINNED_PATH_DEPENDENCIES.md.
    //
    // Deliberately no commit_sha here: this policy is an AUTHORIZATION/
    // SAFETY allowlist only (which packages, at which paths, on which
    // branch) — never the exact upstream commit. The exact commit is
    // resolved once per customer-site Release, from Hub-owned
    // saas-platform Deployment/Release state, by
    // App\Services\Publish\SaasDependencyTargetResolver, and frozen onto
    // that Release by App\Services\Publish\ArtifactDependencySnapshotService.
    // See docs/PINNED_PATH_DEPENDENCIES.md.
    'artifact_dependency_policies' => [
        'customer-site' => [
            // Rollout switch: remains off through mixed-version operation and
            // is enabled only after both capable agents are heartbeating.
            'required' => (bool) env('DEPLOYMENT_CUSTOMER_SITE_DEPENDENCY_PINNING', false),
            'dependencies' => array_map(static fn (array $package): array => [
                'project_id' => 'saas-platform',
                'repository_mapping' => 'saas-platform',
                'branch' => 'main',
                'package_name' => $package[0],
                'source_path' => $package[1],
                'destination_path' => '../saas-platform/' . $package[1],
            ], [
                ['saas-platform/modules-tickets', 'packages/saas-platform/modules/tickets'],
                ['saas-platform/modules-forms', 'packages/saas-platform/modules/forms'],
                ['saas-platform/modules-crm', 'packages/saas-platform/modules/crm'],
                ['saas-platform/modules-seo-advanced', 'packages/saas-platform/modules/seo-advanced'],
                ['saas-platform/core-utils', 'packages/saas-platform/core-utils'],
                ['saas-platform/modules-theme-runtime', 'packages/saas-platform/modules/theme-runtime'],
                ['saas-platform/modules-extension-sdk', 'packages/saas-platform/modules/extension-sdk'],
            ]),
        ],
    ],
    'min_local_agent_version_for_dependency_pinning' => (string) env('DEPLOYMENT_MIN_LOCAL_AGENT_VERSION_FOR_DEPENDENCY_PINNING', '1.5.0'),
    'min_server_agent_version_for_dependency_pinning' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_DEPENDENCY_PINNING', '1.4.0'),

    /*
    |--------------------------------------------------------------------------
    | Laravel release completeness (permanent fix)
    |--------------------------------------------------------------------------
    |
    | The fail-closed Laravel release gate (agent/lib/ReleaseValidator.php)
    | is enforced by the Server Agent itself, so an artifact-based
    | deployment must never be dispatched to an agent build older than the
    | one that carries that gate. AgentJobService::claimNextJob() fails the
    | deployment at claim time (failure_code = agent_protocol_incompatible)
    | when the server's heartbeated Agent version is missing or below this
    | value.
    |
    */
    'min_server_agent_version_for_artifact' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_ARTIFACT', '1.2.0'),

    // First Server Agent release that executes and reports the explicit
    // project-level customer-facing HTTP health contract.
    'min_server_agent_version_for_http_health' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_HTTP_HEALTH', '1.3.0'),

    // First Server Agent release that validates served persistence links and
    // PHP-FPM write access, rolling back before reporting activation success.
    'min_server_agent_version_for_persistent_runtime' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_PERSISTENT_RUNTIME', '1.3.4'),

    // SaaS persistence has a narrower shared/runtime permission contract than
    // the customer-site implementation introduced in 1.3.4. Keep this gate
    // project-specific so existing customer-site deployments remain valid
    // while saas-platform fails closed until the matching helper is active.
    'min_server_agent_version_for_saas_persistent_runtime' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_SAAS_PERSISTENT_RUNTIME', '1.3.5'),

    // Root-cause fix (Deployment #183/#184): the first Server Agent
    // release that correctly gives before_activation maintenance and
    // artifact activation their own log sequences and fails closed when
    // a required before_activation step fails (agent/lib/PipelineExecutor.php,
    // commit bcc7670f). Deliberately defaulted to the CURRENT '1.4.0'
    // baseline, not '1.4.1', and deliberately NOT yet consulted by any
    // deploy-blocking gate (see AgentJobService/AgentTaskService — no
    // call site references this key) — activating it as an actual block
    // before every existing 1.4.0 Server Agent has had the chance to
    // complete the one-time exact-commit self-upgrade would recreate
    // exactly the kind of unrecoverable bootstrap deadlock this whole
    // mechanism exists to avoid. See
    // Agent::enforcesPreActivationMaintenanceOrdering() for the
    // capability check this key backs; wiring it into the deploy-claim
    // path is a deliberate, separate follow-up once the transition is
    // confirmed safe in production.
    'min_server_agent_version_for_pre_activation_maintenance' => (string) env('DEPLOYMENT_MIN_SERVER_AGENT_VERSION_FOR_PRE_ACTIVATION_MAINTENANCE', '1.4.1'),

    /*
    |--------------------------------------------------------------------------
    | Laravel release completeness — Local Agent minimum (permanent fix)
    |--------------------------------------------------------------------------
    |
    | Artifacts must be produced by a Local Agent build that embeds the
    | in-artifact release manifest (.deployment/release-manifest.json),
    | runs the build-time vendor/build gate, and resolves input only from an
    | isolated source workspace. LocalAgentArtifactController rejects uploads
    | from an older/unknown Local Agent (fail-closed).
    |
    */
    'min_local_agent_version_for_artifact' => (string) env('DEPLOYMENT_MIN_LOCAL_AGENT_VERSION_FOR_ARTIFACT', '1.4.7'),

    // Current Local Agent release required for assigned artifact uploads.
    // This gate tracks the shipped Agent version; unassigned/manual artifact
    // uploads remain governed by the older release-manifest minimum above.
    'min_local_agent_version_for_assigned_artifact' => (string) env('DEPLOYMENT_MIN_LOCAL_AGENT_VERSION_FOR_ASSIGNED_ARTIFACT', '1.5.4'),

    // First Agent protocol that fetches and verifies an exact-commit Linux
    // upgrade package. Older capable Agents use the explicit bootstrap mode.
    'min_local_agent_version_for_exact_commit_upgrade' => (string) env('DEPLOYMENT_MIN_LOCAL_AGENT_VERSION_FOR_EXACT_COMMIT_UPGRADE', '1.5.2'),

    // Root-cause fix (commit 9f7adfd shipped the Server Agent
    // package-build poller and materializer without a matching Local
    // Agent version bump, leaving a real, already-queued
    // ServerAgentPackageBuildJob unclaimable by every existing 1.5.4
    // builder): first Local Agent release that polls
    // /api/local-agent/server-agent-package-jobs/next and reports
    // capabilities['server_agent_package_build']. See
    // LocalAgent::supportsServerAgentPackageBuild() for the version +
    // capability check this key backs, and
    // ServerAgentControlJobService::queueUpgrade() for the fail-closed
    // gate that consults it before queueing a new build job — never
    // consulted by LocalAgentControlJobService::queueUpgrade() itself,
    // so a stale builder can always still be offered its own exact-commit
    // self-upgrade to reach this version in the first place.
    'min_local_agent_version_for_server_agent_package_build' => (string) env('DEPLOYMENT_MIN_LOCAL_AGENT_VERSION_FOR_SERVER_AGENT_PACKAGE_BUILD', '1.5.5'),

    // A production artifact must be built from fresh workspace evidence
    // reported by the one authoritative Agent configured on the Project.
    'artifact_workspace_report_max_age_seconds' => (int) env('DEPLOYMENT_ARTIFACT_WORKSPACE_REPORT_MAX_AGE_SECONDS', 300),

    // Maximum age of an Agent runtime snapshot (sentinel.runtime.v1) the Hub
    // accepts on heartbeat and uses as Sentinel evidence. Read as
    // deployment.runtime_snapshot_freshness_seconds by both heartbeat
    // controllers and the Sentinel readers, so it lives at this level.
    'runtime_snapshot_freshness_seconds' => (int) env('DEPLOYMENT_RUNTIME_SNAPSHOT_FRESHNESS_SECONDS', 300),

    /*
    |--------------------------------------------------------------------------
    | Sentinel file-level verification
    |--------------------------------------------------------------------------
    |
    | When enabled, the Sentinel verifier performs strict comparison of the
    | artifact's file manifest (generated at build time and embedded in the
    | artifact ZIP) against the Server Agent's observed file manifest
    | (collected at runtime from the active release directory).
    |
    | DISABLED BY DEFAULT — requires explicit operator approval to enable.
    | Do not enable in production until all participants have reviewed the
    | security implications and comparison policy.
    |
    | When enabled:
    | - The Local Agent must embed a deterministic file manifest in the artifact
    | - The Server Agent must observe the file manifest from the active release
    | - The Hub compares expected vs observed manifest hashes, entry counts,
    |   total sizes, and can perform detailed file-by-file comparison
    | - Any confirmed missing or hash-mismatched required file => FAIL
    | - Invalid, incomplete, stale, or unreadable evidence => UNKNOWN
    | - Wrong-target evidence must never pass; reports attribution failure
    | - EXTRA files follow explicit reviewed policy
    |
    | Security controls:
    | - Bounded traversal: only the exact authorized release root is scanned
    | - Symlinks/junctions never followed outside the release root
    | - File count, total bytes hashed, and execution time are bounded
    | - Files changing during hashing are treated conservatively (mismatch)
    | - No absolute filesystem paths or file contents exposed in UI
    | - No secrets or credential material in manifests
    | - Sensitive path details suppressed in UI display
    |
    | Comparison scope (feature-flagged):
    | - 'full': compare all files in the manifest
    | - 'source_only': compare only tracked source files (exclude vendor/, public/build/)
    | - Future scopes can be added via configuration
    */
    'sentinel' => [
        'file_verification_enabled' => (bool) env('SENTINEL_FILE_VERIFICATION_ENABLED', false),
        'file_comparison_scope' => (string) env('SENTINEL_FILE_COMPARISON_SCOPE', 'full'),
        
        // Server Agent file observation limits (defense in depth)
        'file_observation_max_files' => (int) env('SENTINEL_FILE_OBSERVATION_MAX_FILES', 10000),
        'file_observation_max_total_bytes' => (int) env('SENTINEL_FILE_OBSERVATION_MAX_TOTAL_BYTES', 500 * 1024 * 1024),
        'file_observation_max_execution_seconds' => (int) env('SENTINEL_FILE_OBSERVATION_MAX_EXECUTION_SECONDS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Disk guard (disk:guard)
    |--------------------------------------------------------------------------
    |
    | The 2026-12-01 production incident filled the root filesystem and made
    | SQLite writes fail during a deployment. artifacts:cleanup only removes
    | Hub artifacts; it never touched the older release backups, rotated
    | logs and abandoned temp trees that filled the disk.
    |
    | disk:guard wraps the existing workspace Server Disk Janitor, whose
    | allowlist protects .env, databases, media/uploads, active releases and
    | rollback targets. Below threshold_percent nothing runs. Above it the
    | janitor runs with dry_run=false; emergency_percent ignores the cooldown
    | because waiting an hour at 95% is worse than an extra scan.
    |
    | The scheduler cron runs as root (see docs/ops/scheduler.crontab.example),
    | which the janitor needs for root-owned logs and backups.
    |
    */
    'disk_guard' => [
        'enabled' => (bool) env('DISK_GUARD_ENABLED', true),
        'scheduled_cleanup_enabled' => (bool) env('DISK_GUARD_SCHEDULED_CLEANUP_ENABLED', true),
        'path' => (string) env('DISK_GUARD_PATH', '/'),
        'threshold_percent' => (float) env('DISK_GUARD_THRESHOLD_PERCENT', 85),
        'emergency_percent' => (float) env('DISK_GUARD_EMERGENCY_PERCENT', 90),
        'min_interval_minutes' => (int) env('DISK_GUARD_MIN_INTERVAL_MINUTES', 60),
        'timeout_seconds' => (int) env('DISK_GUARD_TIMEOUT_SECONDS', 900),
        'janitor_binary' => (string) env('DISK_GUARD_JANITOR_BINARY', '/var/www/agents/bin/agent'),
        'janitor_workspace' => (string) env('DISK_GUARD_JANITOR_WORKSPACE', '/var/www/agents'),
        'janitor_policy' => (string) env('DISK_GUARD_JANITOR_POLICY', '/var/www/agents/disk-janitor.json'),
        'state_path' => (string) env('DISK_GUARD_STATE_PATH', storage_path('app/disk-guard.json')),
        'retention_overrides' => array_filter([
            'deploy-backups' => array_filter([
                'keep_newest' => env('DISK_GUARD_DEPLOY_BACKUPS_KEEP') !== null ? max(1, (int) env('DISK_GUARD_DEPLOY_BACKUPS_KEEP')) : null,
                'min_age_days' => env('DISK_GUARD_DEPLOY_BACKUPS_MIN_AGE_DAYS') !== null ? max(0, (int) env('DISK_GUARD_DEPLOY_BACKUPS_MIN_AGE_DAYS')) : null,
            ], static fn ($v): bool => $v !== null),
            'release-dirs' => array_filter([
                'keep_newest' => env('DISK_GUARD_RELEASE_DIRS_KEEP') !== null ? max(1, (int) env('DISK_GUARD_RELEASE_DIRS_KEEP')) : null,
            ], static fn ($v): bool => $v !== null),
            'hub-service-backups' => array_filter([
                'keep_newest' => env('DISK_GUARD_HUB_BACKUPS_KEEP') !== null ? max(1, (int) env('DISK_GUARD_HUB_BACKUPS_KEEP')) : null,
            ], static fn ($v): bool => $v !== null),
            'db-dump-backups' => array_filter([
                'keep_newest' => env('DISK_GUARD_DB_DUMPS_KEEP') !== null ? max(1, (int) env('DISK_GUARD_DB_DUMPS_KEEP')) : null,
            ], static fn ($v): bool => $v !== null),
        ], static fn (array $v): bool => $v !== []),
    ],

    // Hub-synced retention defaults sent to Server Agents on deployment jobs.
    // Server-local config.php values still act as fallback/override when set.
    'artifact_retention_count' => max(1, (int) env('DEPLOYMENT_ARTIFACT_RETENTION_COUNT', 3)),
    'release_retention_count' => max(1, (int) env('DEPLOYMENT_RELEASE_RETENTION_COUNT', 5)),

    'server_disk_agent' => [
        'secret' => (string) env('SERVER_DISK_AGENT_SECRET', ''),
        'customer_packages_glob' => (string) env(
            'SERVER_DISK_AGENT_CUSTOMER_PACKAGES_GLOB',
            '/var/www/saas-platform/storage/app/install-packages/*.zip'
        ),
        'customer_packages_keep' => max(1, (int) env('SERVER_DISK_AGENT_CUSTOMER_PACKAGES_KEEP', 5)),
        'customer_packages_auto_prune' => (bool) env('SERVER_DISK_AGENT_CUSTOMER_PACKAGES_AUTO_PRUNE', true),
        'protected_package_paths' => [],
        'saas_platform_env_path' => (string) env(
            'SERVER_DISK_AGENT_SAAS_ENV_PATH',
            '/var/www/saas-platform/.env'
        ),
    ],

];
