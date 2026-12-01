# Disk guard (`disk:guard`)

The root filesystem filled on 2026-12-01 and SQLite could no longer write
deployment/audit rows, so deployment #457 failed after 13 seconds. The
Hub's own `artifacts:cleanup` only reclaims Hub artifacts; it does not
touch older release backups, rotated root logs, abandoned build trees or
database dumps. `disk:guard` covers those through the existing workspace
Server Disk Janitor (`/var/www/agents`, policy `disk-janitor.json`).

## Behaviour

- Scheduled every 15 minutes from `routes/console.php`.
- Below `DISK_GUARD_THRESHOLD_PERCENT` (default 85%) it exits before
  starting the janitor. A healthy artifact deploy temporarily sits near
  78% (live release plus its rollback backup), so a 75% trigger would run
  without being able to reclaim anything.
- At or above the threshold it runs
  `php /var/www/agents/bin/agent run disk.clean --target=server-disk-janitor`
  with `{"dry_run":false}`; the janitor's allowlist and protection rules
  still protect `.env`, databases, media/uploads, active releases and
  rollback targets.
- A destructive run is recorded in `storage/app/disk-guard.json` and
  repeated at most once per `DISK_GUARD_MIN_INTERVAL_MINUTES` (default
  60). At or above `DISK_GUARD_EMERGENCY_PERCENT` (default 90%) the
  cooldown is ignored.
- Every run writes an `audit_log_entries` row with exit code and usage
  before/after. If the disk is too full for that insert, the file log
  remains the evidence.
- Janitor missing, non-executable, timed out or reporting failure exits
  non-zero, so `schedule:run` output/monitoring can surface it.

## Manual verification

```bash
cd /var/www/deployment-system/service
php artisan disk:guard --dry-run          # report only
php artisan disk:guard --force            # run regardless of threshold
php artisan schedule:list | grep disk     # confirm the schedule is visible
```

The scheduler entry must run as root (the production crontab already does),
because the janitor targets root-owned rotated logs and deployment backups.
