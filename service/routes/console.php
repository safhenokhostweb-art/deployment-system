<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Requires a single `php artisan schedule:run` cron entry in production
// (see docs/ops/scheduler.md). withoutOverlapping guards each command
// against a slow run still executing when the next tick fires;
// onOneServer guards against duplicate runs if this app is ever deployed
// to more than one web node sharing the same cache store.
Schedule::command('agent-nonces:prune')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('deployments:detect-stalled')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Root-cause fix: PublishJob's own lease-expiry sweep — deliberately on a
// much tighter cadence than deployments:detect-stalled above since a
// developer waiting on their own publish notices a stuck status within
// a minute, not five. See RecoverStalePublishJobs/StalePublishJobRecoveryService.
Schedule::command('deployments:recover-stale')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Root-cause fix: WebhookDelivery's own PROCESSING-lease sweep (120s
// lease, see WebhookDeliveryOwnershipService::PROCESSING_LEASE_SECONDS) --
// same tight cadence as the PublishJob sweep above, since a stuck webhook
// otherwise silently delays Release preparation for that push.
Schedule::command('webhooks:recover-stale')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Phase 4-J: same 5-minute cadence DetectOfflineAgents' own sweep-window
// math assumes (see its docblock) — changing this interval without
// updating SWEEP_MINUTES there would open a gap where a transition is
// missed entirely.
Schedule::command('agents:detect-offline')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('deployment-system:prune-logs')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// Phase 5.2: checks for LocalChangeDetectionJob rows stable long enough
// to auto-publish. Every five minutes is coarser than the stability
// window's own math needs to be exact for (unlike DetectOfflineAgents'
// transition-detection, this command mutates status the moment it acts,
// so it can never reprocess the same row twice) — just frequent enough
// that Auto Mode doesn't feel sluggish.
Schedule::command('publish:auto-publish-stable-changes')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Root-cause fix (customer-site direct-GitHub-dependency removal):
// deletes artifacts past their retention window and uploads abandoned
// mid-flight (phase one done, phase two never happened) — see
// CleanupArtifacts and ArtifactService::cleanupOldArtifacts() (which
// already handles per-project retention count on every upload).
Schedule::command('artifacts:cleanup')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Deployed-artifact retention (DeployedArtifactPruner): keeps the newest
// DEPLOYMENT_ARTIFACT_KEEP_DEPLOYED per project plus live, rollback target
// and in-flight artifacts. Runs only once the operator opts in with
// DEPLOYMENT_ARTIFACT_PRUNE_DEPLOYED_AUTO=true after reviewing a dry run.
Schedule::command('artifacts:prune-deployed --execute')
    ->dailyAt('04:30')
    ->when(fn (): bool => (bool) config('deployment.artifact_prune_deployed_auto'))
    ->withoutOverlapping()
    ->onOneServer();

// Root-cause fix (release-orchestration bootstrap deadlock): a Release
// stranded awaiting_artifact by a temporarily-ineligible authoritative
// build Agent (most commonly: an exact-commit self-upgrade in flight) has
// no other path back to building — GitHub never redelivers a push on its
// own. Same 5-minute cadence as the other sweep commands above; cheap and
// idempotent, so a persistently-ineligible Release costs nothing extra.
Schedule::command('releases:retry-awaiting-artifact')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Disk guard: runs the Server Disk Janitor (real deletions, not a dry run)
// whenever the root filesystem crosses DISK_GUARD_THRESHOLD_PERCENT. Below
// the threshold the command exits before touching the janitor, so the
// every-fifteen-minute cadence is cheap; an internal cooldown keeps a
// persistently-full disk from triggering a full scan on every tick.
Schedule::command('disk:guard')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer()
    ->when(fn (): bool => (bool) config('deployment.disk_guard.enabled'));

// Daily routine retention sweep (respects min_age_days, keeps newest backups):
// prevents old logs, expired cache, and excess backups from accumulating
// until the disk hits the emergency threshold.
Schedule::command('disk:guard --scheduled')
    ->dailyAt('03:30')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->when(fn (): bool => (bool) config('deployment.disk_guard.enabled')
        && (bool) config('deployment.disk_guard.scheduled_cleanup_enabled', true));

// Customer update package retention (Server Disk Janitor): keeps the newest
// SERVER_DISK_AGENT_CUSTOMER_PACKAGES_KEEP (default 5) packages and protects
// any active/in-use package, pruning older archives automatically without SSH.
Schedule::command('server-disk:prune-customer-packages')
    ->hourly()
    ->when(fn (): bool => (bool) config('deployment.server_disk_agent.customer_packages_auto_prune', true))
    ->withoutOverlapping()
    ->onOneServer();
