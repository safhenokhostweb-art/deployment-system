<?php

namespace App\Console\Commands;

use App\Services\Ops\ServerDiskAgentService;
use Illuminate\Console\Command;

/**
 * Scheduled retention command for customer-site update packages managed by
 * Server Disk Janitor (ServerDiskAgentService).
 *
 * Keeps the newest N (default 5) packages and protects any active/in-use
 * package, deleting older excess archives automatically without manual SSH.
 */
class PruneCustomerPackages extends Command
{
    protected $signature = 'server-disk:prune-customer-packages
        {--dry-run : Report the retention plan without deleting files}
        {--protected=* : Additional active or in-use package paths to protect}';

    protected $description = 'Keep the newest customer update packages (default 5) and prune older ones while protecting active packages';

    public function handle(ServerDiskAgentService $diskAgent): int
    {
        $dryRun = (bool) $this->option('dry-run');
        /** @var list<string> $protected */
        $protected = array_values(array_filter(
            array_map('strval', (array) $this->option('protected')),
            fn (string $v): bool => $v !== ''
        ));

        $result = $diskAgent->pruneCustomerPackages(
            protectedPaths: $protected,
            dryRun: $dryRun,
            actor: 'scheduler:server-disk:prune-customer-packages',
        );

        $this->info(sprintf(
            'Customer update packages retention%s: total=%d, kept=%d, protected=%d, pruned=%d, reclaimed=%d bytes.',
            $dryRun ? ' (dry run)' : '',
            (int) ($result['total_packages'] ?? 0),
            count((array) ($result['kept_paths'] ?? [])),
            count((array) ($result['protected_paths'] ?? [])),
            count((array) ($result['pruned_paths'] ?? [])),
            (int) ($result['reclaimed_bytes'] ?? 0),
        ));

        return self::SUCCESS;
    }
}
