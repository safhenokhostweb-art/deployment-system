<?php

namespace App\Services\Ops;

use App\Models\AuditLogEntry;
use Illuminate\Support\Facades\Log;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Full-server disk audit & safe cleanup service for deployment-system.
 *
 * Scans non-critical, reclaimable server paths across 4 allowlisted categories
 * and executes path-guarded deletions while strictly protecting application
 * code, databases, .env files, and active tenant/platform media.
 */
class ServerDiskAgentService
{
    public const ALLOWED_CATEGORIES = [
        'deploy_artifacts_releases',
        'system_webserver_logs',
        'package_build_caches',
        'temp_and_migrated_backups',
    ];

    private const FORBIDDEN_PREFIXES = [
        '/var/lib/mysql',
        '/var/lib/postgresql',
        '/var/www/saas-platform/app',
        '/var/www/saas-platform/storage/app/public',
        '/var/www/saas-platform/storage/app/private',
        '/var/www/customer-site/app',
        '/var/www/customer-site/storage',
        '/var/www/cust_site_',
        '/var/www/customer-site-shared',
        '/var/www/sandogh-current',
        '/var/www/sandogh-previous',
        '/var/www/deployment-system/service/app',
        '/var/www/deployment-system/persistent/database',
        'C:\\laragon\\www\\saas-platform\\app',
        'C:\\laragon\\www\\saas-platform\\storage\\app\\public',
        'C:\\laragon\\www\\saas-platform\\storage\\app\\private',
        'C:\\laragon\\www\\customer-site\\app',
        'C:\\laragon\\www\\customer-site\\storage',
        'C:\\laragon\\www\\deployment-system\\service\\app',
        'C:\\laragon\\www\\deployment-system\\persistent\\database',
    ];

    private const ALLOWED_ROOTS = [
        '/var/www/',
        '/var/log/',
        '/var/cache/',
        '/opt/deployment-agent/storage/logs/',
        '/root/',
        '/home/deployment-agent/',
        '/var/lib/nginx/body/',
        '/tmp/',
        '/var/tmp/',
        'C:\\laragon\\www\\',
        'C:\\laragon\\logs\\',
        'C:\\laragon\\tmp\\',
        'C:\\Windows\\Temp\\',
        'C:\\Users\\',
    ];

    private const ALLOWED_EXACT_PATHS = [
        '/var/cache/apt/archives',
        '/var/log/journal',
        '/root/.npm',
        '/root/.cache',
        '/var/www/deployment-system/persistent/artifacts',
        'C:\\laragon\\www\\saas-platform\\storage\\app\\install-packages',
        'C:\\laragon\\www\\saas-platform\\storage\\logs',
        'C:\\laragon\\www\\saas-platform\\storage\\framework\\cache',
        'C:\\laragon\\www\\saas-platform\\storage\\framework\\views',
        'C:\\laragon\\www\\saas-platform\\storage\\framework\\sessions',
        'C:\\laragon\\www\\deployment-system\\service\\storage\\logs',
        'C:\\laragon\\www\\deployment-system\\service\\storage\\framework\\cache',
        'C:\\laragon\\www\\deployment-system\\persistent\\artifacts',
    ];

    /**
     * @return array<string, mixed>
     */
    public function diskStats(?string $mountPath = null): array
    {
        $path = $mountPath ?: (string) config('deployment.disk_guard.path', '/');
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            $fallback = base_path();
            $total = @disk_total_space($fallback) ?: 0;
            $free = @disk_free_space($fallback) ?: 0;
            $path = $fallback;
        }

        $totalInt = (int) $total;
        $freeInt = (int) $free;
        $usedInt = max(0, $totalInt - $freeInt);
        $usedPercent = $totalInt > 0 ? round(($usedInt / $totalInt) * 100, 1) : 0.0;

        return [
            'device' => PHP_OS_FAMILY === 'Windows' ? 'local' : '/dev/vda1',
            'mount' => $path,
            'total_bytes' => $totalInt,
            'used_bytes' => $usedInt,
            'free_bytes' => $freeInt,
            'used_percent' => $usedPercent,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function audit(): array
    {
        $categories = [
            $this->scanDeployArtifacts(),
            $this->scanSystemAndWebserverLogs(),
            $this->scanPackageBuildCaches(),
            $this->scanTempAndMigratedBackups(),
        ];

        return [
            'ok' => true,
            'disk' => $this->diskStats(),
            'categories' => $categories,
            'customer_packages_retention' => $this->summarizeCustomerPackageRetention(),
            'protected_notice' => 'فایل‌های هسته، دیتابیس‌ها، .env و رسانه‌های فعال محافظت شده‌اند.',
            'audited_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param list<string> $categories
     * @param list<string> $paths
     * @param list<string> $protectedPaths
     * @return array<string, mixed>
     */
    public function cleanup(
        array $categories,
        array $paths,
        string $actor = 'system',
        ?string $ipAddress = null,
        array $protectedPaths = []
    ): array {
        $safeCategories = array_values(array_intersect($categories, self::ALLOWED_CATEGORIES));
        $diskBefore = $this->diskStats();
        $protectedSet = $this->resolveProtectedPackageSet($protectedPaths);

        $targets = [];
        foreach ($paths as $rawPath) {
            if (!is_string($rawPath)) {
                continue;
            }
            $normalized = $this->normalizePath($rawPath);
            if ($normalized !== '' && $this->isSafePath($normalized)) {
                $targets[] = $normalized;
            }
        }

        if ($safeCategories !== []) {
            $audit = $this->audit();
            foreach ($audit['categories'] as $cat) {
                if (!in_array($cat['key'] ?? '', $safeCategories, true)) {
                    continue;
                }
                foreach ($cat['items'] ?? [] as $item) {
                    $p = (string) ($item['path'] ?? '');
                    if ($p !== '' && $this->isSafePath($p)) {
                        $targets[] = $p;
                    }
                }
            }
        }

        $targets = array_values(array_unique($targets));
        $deletedCount = 0;
        $reclaimedBytes = 0;
        $skipped = [];
        $skippedDetails = [];

        foreach ($targets as $target) {
            if (!file_exists($target) && !is_link($target)) {
                continue;
            }

            if (is_link($target) || $this->isProtectedPackagePath($target, $protectedSet)) {
                $skipped[] = $target;
                $skippedDetails[$target] = 'Protected (symlink or active package)';
                continue;
            }

            [$size, $files] = $this->measurePath($target);
            $deleteResult = $this->deletePath($target);
            if ($deleteResult['success']) {
                $deletedCount += max(1, $files);
                $reclaimedBytes += $size;
            } else {
                $skipped[] = $target;
                $skippedDetails[$target] = $deleteResult['error'] ?? 'Unknown error';
            }
        }

        $diskAfter = $this->diskStats();

        try {
            AuditLogEntry::record(
                actorType: AuditLogEntry::ACTOR_AGENT,
                actorIdentifier: $actor,
                action: 'server_disk_agent.cleanup',
                metadata: [
                    'categories' => $safeCategories,
                    'requested_paths_count' => count($targets),
                    'deleted_count' => $deletedCount,
                    'reclaimed_bytes' => $reclaimedBytes,
                    'skipped_count' => count($skipped),
                    'skipped_details' => $skippedDetails,
                ],
                ipAddress: $ipAddress,
            );
        } catch (Throwable) {
            // Audit log failure must not fail cleanup response.
        }

        return [
            'ok' => true,
            'deleted_count' => $deletedCount,
            'reclaimed_bytes' => $reclaimedBytes,
            'skipped_paths' => $skipped,
            'skipped_details' => $skippedDetails,
            'disk_before' => $diskBefore,
            'disk_after' => $diskAfter,
        ];
    }

    /**
     * Enforce the customer update package retention policy (keep newest N,
     * default 5, while always protecting active/in-use packages).
     *
     * @param list<string> $protectedPaths
     * @return array<string, mixed>
     */
    public function pruneCustomerPackages(
        array $protectedPaths = [],
        bool $dryRun = false,
        string $actor = 'system',
        ?string $ipAddress = null
    ): array {
        $diskBefore = $this->diskStats();
        $keepCount = max(1, (int) config('deployment.server_disk_agent.customer_packages_keep', 5));
        $plan = $this->planCustomerPackageRetention($protectedPaths, $keepCount);

        $keptPaths = [];
        $activeProtectedPaths = [];
        $prunedPaths = [];
        $skippedPaths = [];
        $deletedCount = 0;
        $reclaimedBytes = 0;

        foreach ($plan as $entry) {
            $path = $entry['path'];
            $decision = $entry['decision'];

            if ($decision === 'keep_newest') {
                $keptPaths[] = $path;
                continue;
            }

            if ($decision === 'protected') {
                $activeProtectedPaths[] = $path;
                continue;
            }

            if ($dryRun) {
                $prunedPaths[] = $path;
                continue;
            }

            if (!file_exists($path) || is_link($path) || !$this->isSafePath($path)) {
                $skippedPaths[] = $path;
                continue;
            }

            [$size, $files] = $this->measurePath($path);
            $deleteResult = $this->deletePath($path);
            if (!empty($deleteResult['success'])) {
                $deletedCount += max(1, $files);
                $reclaimedBytes += $size;
                $prunedPaths[] = $path;
            } else {
                $skippedPaths[] = $path;
            }
        }

        $diskAfter = $this->diskStats();

        $auditMetadata = [
            'dry_run' => $dryRun,
            'keep_count' => $keepCount,
            'total_packages' => count($plan),
            'kept_count' => count($keptPaths),
            'protected_count' => count($activeProtectedPaths),
            'pruned_count' => count($prunedPaths),
            'deleted_count' => $deletedCount,
            'reclaimed_bytes' => $reclaimedBytes,
            'skipped_count' => count($skippedPaths),
            'pruned_paths' => $prunedPaths,
            'protected_paths' => $activeProtectedPaths,
        ];

        Log::info('ServerDiskAgentService: customer update packages retention run', $auditMetadata);

        try {
            AuditLogEntry::record(
                actorType: $actor === 'system' ? AuditLogEntry::ACTOR_SYSTEM : AuditLogEntry::ACTOR_AGENT,
                actorIdentifier: $actor,
                action: 'server_disk_agent.customer_packages_pruned',
                metadata: $auditMetadata,
                ipAddress: $ipAddress,
            );
        } catch (Throwable) {
            // Audit log failure must not fail retention response.
        }

        return [
            'ok' => true,
            'dry_run' => $dryRun,
            'keep_count' => $keepCount,
            'total_packages' => count($plan),
            'kept_paths' => $keptPaths,
            'protected_paths' => $activeProtectedPaths,
            'pruned_paths' => $prunedPaths,
            'deleted_count' => $deletedCount,
            'reclaimed_bytes' => $reclaimedBytes,
            'skipped_paths' => $skippedPaths,
            'disk_before' => $diskBefore,
            'disk_after' => $diskAfter,
        ];
    }

    /**
     * @param list<string> $explicitProtectedPaths
     * @return list<array{path: string, version: ?string, mtime: int, size_bytes: int, file_count: int, decision: string}>
     */
    public function planCustomerPackageRetention(array $explicitProtectedPaths = [], ?int $keepCount = null): array
    {
        $pattern = (string) config(
            'deployment.server_disk_agent.customer_packages_glob',
            '/var/www/saas-platform/storage/app/install-packages/*.zip'
        );
        $keep = max(1, $keepCount ?? (int) config('deployment.server_disk_agent.customer_packages_keep', 5));
        $matches = @glob($pattern, GLOB_NOSORT) ?: [];
        if ($matches === []) {
            return [];
        }

        $protectedSet = $this->resolveProtectedPackageSet($explicitProtectedPaths, dirname($pattern));

        $entries = [];
        foreach ($matches as $rawPath) {
            $normalized = $this->normalizePath($rawPath);
            if ($normalized === '' || is_link($normalized) || !$this->isSafePath($normalized)) {
                continue;
            }

            $entries[] = [
                'path' => $normalized,
                'version' => $this->extractPackageVersion($normalized),
                'mtime' => (int) (@filemtime($normalized) ?: 0),
            ];
        }

        usort($entries, function (array $a, array $b): int {
            if ($a['version'] !== null && $b['version'] !== null) {
                $cmp = version_compare($b['version'], $a['version']);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            $mtimeCmp = $b['mtime'] <=> $a['mtime'];
            if ($mtimeCmp !== 0) {
                return $mtimeCmp;
            }

            return strcmp(basename($b['path']), basename($a['path']));
        });

        $plan = [];
        foreach ($entries as $index => $entry) {
            $path = $entry['path'];
            [$size, $files] = $this->measurePath($path);

            $decision = match (true) {
                $index < $keep => 'keep_newest',
                $this->isProtectedPackagePath($path, $protectedSet) => 'protected',
                default => 'prune',
            };

            $plan[] = [
                'path' => $path,
                'version' => $entry['version'],
                'mtime' => $entry['mtime'],
                'size_bytes' => $size,
                'file_count' => max(1, $files),
                'decision' => $decision,
            ];
        }

        return $plan;
    }

    public function isSafePath(string $path): bool
    {
        $normalized = $this->normalizePath($path);
        if ($normalized === '' || str_contains($normalized, '..') || preg_match('/[\x00-\x1F\x7F]/', $normalized)) {
            return false;
        }

        $isAbsolute = $normalized[0] === '/' || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:[\/\\\\]/', $normalized) === 1);
        if (!$isAbsolute) {
            return false;
        }

        $base = basename($normalized);
        if ($base === '.env' || str_starts_with($base, '.env.')) {
            return false;
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            $normPrefix = $this->normalizePath($prefix);
            if ($normalized === $normPrefix || str_starts_with($normalized, $normPrefix . '/') || str_starts_with($normalized, $normPrefix . '\\')) {
                return false;
            }
        }

        $extraRoots = array_map(
            fn ($r) => rtrim($this->normalizePath((string) $r), '/') . '/',
            (array) config('deployment.server_disk_agent.extra_allowed_roots', [])
        );

        foreach (array_merge(self::ALLOWED_ROOTS, $extraRoots) as $root) {
            $normRoot = $this->normalizePath($root);
            $normRoot = rtrim($normRoot, '/') . '/';
            if ($normRoot !== '/' && str_starts_with($normalized, $normRoot)) {
                return true;
            }
        }

        $exactPaths = array_map(fn ($p) => $this->normalizePath($p), self::ALLOWED_EXACT_PATHS);
        return in_array($normalized, $exactPaths, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function scanDeployArtifacts(): array
    {
        $items = [];
        $override = config('deployment.server_disk_agent.scan_overrides.deploy_artifacts_releases');

        if (is_array($override)) {
            $items = $this->collectGlobItems($override, 'آرشیو یا نسخه قدیمی استقرار');
        } else {
            $items = array_merge(
                $this->collectGlobItems([
                    '/var/www/*.backup-*',
                    '/var/www/*.failed-*',
                    '/var/www/*-backup-*',
                    '/var/www/sandogh-release*',
                    'C:\\laragon\\www\\*.backup-*',
                    'C:\\laragon\\www\\*.failed-*',
                    'C:\\laragon\\www\\*-backup-*',
                    'C:\\laragon\\www\\sandogh-release*',
                    'C:\\laragon\\www\\saas-platform\\storage\\app\\*.backup-*',
                    'C:\\laragon\\www\\deployment-system\\persistent\\artifacts\\*',
                ], 'نسخه پشتیبان یا ریلیز قدیمی استقرار'),
                $this->collectNewestKept('/var/www/deployment-system/persistent/artifacts/*', 2, 'آرتیفکت قدیمی بیلد استقرار'),
                $this->collectNewestKept('C:\\laragon\\www\\deployment-system\\persistent\\artifacts\\*', 2, 'آرتیفکت قدیمی بیلد استقرار (Windows)'),
                $this->collectPrunableCustomerPackages(),
            );
        }

        return [
            'key' => 'deploy_artifacts_releases',
            'label' => 'آرشیوها و ریلیزهای قدیمی استقرار',
            'description' => 'پوشه‌های .backup-*، .failed-* و آرتیفکت‌های قدیمی‌تر از آخرین نسخه‌های نگهداری‌شده',
            'safety' => 'safe',
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scanSystemAndWebserverLogs(): array
    {
        $override = config('deployment.server_disk_agent.scan_overrides.system_webserver_logs');

        if (is_array($override)) {
            $items = $this->collectGlobItems($override, 'لاگ چرخیده یا قدیمی سیستم');
        } else {
            $items = array_merge(
                $this->collectGlobItems([
                    '/var/log/*.gz',
                    '/var/log/*.1',
                    '/var/log/*.old',
                    '/var/log/nginx/*.gz',
                    '/var/log/nginx/*.1',
                    '/var/log/php*/*.gz',
                    '/var/log/php*/*.1',
                    'C:\\laragon\\logs\\*.log',
                    'C:\\laragon\\logs\\*.log.*',
                    'C:\\laragon\\logs\\nginx\\*.log',
                    'C:\\laragon\\logs\\nginx\\*.log.*',
                    'C:\\laragon\\logs\\php\\*.log',
                    'C:\\laragon\\logs\\php\\*.log.*',
                    'C:\\laragon\\www\\saas-platform\\storage\\logs\\*.log',
                    'C:\\laragon\\www\\saas-platform\\storage\\logs\\*.log.*',
                    'C:\\laragon\\www\\deployment-system\\service\\storage\\logs\\*.log',
                    'C:\\laragon\\www\\deployment-system\\service\\storage\\logs\\*.log.*',
                ], 'لاگ چرخیده و آرشیوشده سیستم/وب‌سرور'),
                $this->collectOlderThanDays('/opt/deployment-agent/storage/logs/*.log', 7, 'لاگ قدیمی ایجنت (بیش از ۷ روز)'),
                $this->collectOlderThanDays('C:\\laragon\\www\\saas-platform\\storage\\logs\\*.log', 7, 'لاگ قدیمی Laravel (بیش از ۷ روز)'),
                $this->collectOlderThanDays('C:\\laragon\\www\\deployment-system\\service\\storage\\logs\\*.log', 7, 'لاگ قدیمی deployment-system (بیش از ۷ روز)'),
            );

            if (is_dir('/var/log/journal')) {
                [$size, $files] = $this->measurePath('/var/log/journal');
                if ($size > 50 * 1024 * 1024) {
                    $items[] = [
                        'path' => '/var/log/journal',
                        'size_bytes' => $size,
                        'file_count' => max(1, $files),
                        'reason' => 'لاگ‌های systemd journal بیش از ۵۰ مگابایت',
                    ];
                }
            }
        }

        return [
            'key' => 'system_webserver_logs',
            'label' => 'لاگ‌های سیستم و وب‌سرور',
            'description' => 'فایل‌های لاگ چرخیده (.gz / .1)، لاگ قدیمی ایجنت و journal حجیم',
            'safety' => 'safe',
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scanPackageBuildCaches(): array
    {
        $override = config('deployment.server_disk_agent.scan_overrides.package_build_caches');

        if (is_array($override)) {
            $items = $this->collectGlobItems($override, 'کش ابزار بیلد و پکیج‌ها');
        } else {
            $items = $this->collectGlobItems([
                '/var/cache/apt/archives/*.deb',
                '/root/.npm',
                '/root/.cache',
                '/home/deployment-agent/.npm',
                '/home/deployment-agent/.cache',
                '/var/lib/nginx/body/*',
                'C:\\Users\\*\\.npm',
                'C:\\Users\\*\\.cache',
                'C:\\Users\\*\\AppData\\Local\\npm-cache',
                'C:\\Users\\*\\AppData\\Local\\Composer',
                'C:\\laragon\\www\\saas-platform\\bootstrap\\cache\\*.php',
                'C:\\laragon\\www\\saas-platform\\storage\\framework\\cache\\data\\*',
                'C:\\laragon\\www\\deployment-system\\service\\bootstrap\\cache\\*.php',
                'C:\\laragon\\www\\deployment-system\\service\\storage\\framework\\cache\\data\\*',
            ], 'کش پکیج‌ها (apt/npm/composer) قابل بازسازی');
        }

        return [
            'key' => 'package_build_caches',
            'label' => 'کش پکیج‌ها و ابزارهای بیلد',
            'description' => 'کش npm، پکیج‌های apt و فایل‌های موقت بدنه درخواست Nginx',
            'safety' => 'safe',
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scanTempAndMigratedBackups(): array
    {
        $override = config('deployment.server_disk_agent.scan_overrides.temp_and_migrated_backups');

        if (is_array($override)) {
            $items = $this->collectGlobItems($override, 'فایل موقت یا بک‌آپ دستی قدیمی');
        } else {
            $items = $this->collectGlobItems([
                '/tmp/*.tar.gz',
                '/tmp/*.zip',
                '/tmp/*.sql',
                '/tmp/*.bak',
                '/var/tmp/*.tar.gz',
                '/var/tmp/*.zip',
                '/var/tmp/*.sql',
                '/var/tmp/*.bak',
                '/root/*.tar.gz',
                '/root/*.zip',
                '/root/*.sql',
                'C:\\Windows\\Temp\\*.tar.gz',
                'C:\\Windows\\Temp\\*.zip',
                'C:\\Windows\\Temp\\*.sql',
                'C:\\Windows\\Temp\\*.bak',
                'C:\\laragon\\tmp\\*.tar.gz',
                'C:\\laragon\\tmp\\*.zip',
                'C:\\laragon\\tmp\\*.sql',
                'C:\\laragon\\tmp\\*.bak',
                'C:\\laragon\\www\\saas-platform\\storage\\app\\temp\\*',
                'C:\\laragon\\www\\saas-platform\\storage\\app\\tmp\\*',
                'C:\\laragon\\www\\saas-platform\\storage\\app\\livewire-tmp\\*',
                'C:\\laragon\\www\\saas-platform\\storage\\app\\backups\\*',
                'C:\\laragon\\www\\saas-platform\\storage\\backups\\*',
                'C:\\laragon\\www\\deployment-system\\service\\storage\\app\\temp\\*',
                'C:\\laragon\\www\\deployment-system\\service\\storage\\app\\tmp\\*',
                'C:\\laragon\\www\\deployment-system\\service\\storage\\app\\backups\\*',
                'C:\\laragon\\www\\deployment-system\\service\\storage\\backups\\*',
            ], 'آرشیو موقت یا بک‌آپ دستی در /tmp و /root');
        }

        return [
            'key' => 'temp_and_migrated_backups',
            'label' => 'فایل‌های موقت و بک‌آپ‌های قدیمی',
            'description' => 'آرشیوهای موقت و دامپ‌های دستی رهاشده در مسیرهای موقت',
            'safety' => 'caution',
            'items' => $items,
        ];
    }

    /**
     * @param list<string> $patterns
     * @return list<array<string, mixed>>
     */
    private function collectGlobItems(array $patterns, string $reason): array
    {
        $items = [];
        $seen = [];

        foreach ($patterns as $pattern) {
            $matches = @glob($pattern, GLOB_NOSORT) ?: [];
            foreach ($matches as $match) {
                $normalized = $this->normalizePath($match);
                if ($normalized === '' || isset($seen[$normalized]) || is_link($normalized)) {
                    continue;
                }
                if (!$this->isSafePath($normalized)) {
                    continue;
                }
                $seen[$normalized] = true;
                [$size, $files] = $this->measurePath($normalized);
                if ($size <= 0 && !is_dir($normalized)) {
                    continue;
                }
                $items[] = [
                    'path' => $normalized,
                    'size_bytes' => $size,
                    'file_count' => max(1, $files),
                    'reason' => $reason,
                ];
            }
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectNewestKept(string $pattern, int $keepCount, string $reason): array
    {
        $matches = @glob($pattern, GLOB_NOSORT) ?: [];
        if (count($matches) <= $keepCount) {
            return [];
        }

        usort($matches, fn (string $a, string $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $prunable = array_slice($matches, $keepCount);

        $items = [];
        foreach ($prunable as $path) {
            $normalized = $this->normalizePath($path);
            if ($normalized === '' || is_link($normalized) || !$this->isSafePath($normalized)) {
                continue;
            }
            [$size, $files] = $this->measurePath($normalized);
            $items[] = [
                'path' => $normalized,
                'size_bytes' => $size,
                'file_count' => max(1, $files),
                'reason' => $reason,
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectOlderThanDays(string $pattern, int $days, string $reason): array
    {
        $cutoff = time() - ($days * 86400);
        $matches = @glob($pattern, GLOB_NOSORT) ?: [];
        $items = [];

        foreach ($matches as $path) {
            $normalized = $this->normalizePath($path);
            if ($normalized === '' || is_link($normalized) || !$this->isSafePath($normalized)) {
                continue;
            }
            $mtime = @filemtime($normalized);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }
            [$size, $files] = $this->measurePath($normalized);
            $items[] = [
                'path' => $normalized,
                'size_bytes' => $size,
                'file_count' => max(1, $files),
                'reason' => $reason,
            ];
        }

        return $items;
    }

    /**
     * @return array{0: int, 1: int} [bytes, file_count]
     */
    private function measurePath(string $path): array
    {
        if (is_file($path)) {
            return [max(0, (int) (@filesize($path) ?: 0)), 1];
        }

        if (!is_dir($path)) {
            return [0, 0];
        }

        $bytes = 0;
        $files = 0;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isLink() || !$file->isFile()) {
                    continue;
                }
                $bytes += max(0, (int) $file->getSize());
                $files++;
                if ($files >= 25000) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->safeLog('debug', 'ServerDiskAgentService: unable to measure directory', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return [$bytes, $files];
    }

    /**
     * @return array{success: bool, error: string|null}
     */
    private function deletePath(string $path): array
    {
        // Special handling for systemd journal - use journalctl vacuum instead of direct deletion
        if ($path === '/var/log/journal') {
            return $this->vacuumSystemdJournal();
        }

        if (is_file($path)) {
            $result = @unlink($path);
            return ['success' => $result, 'error' => $result ? null : 'Permission denied or file in use'];
        }

        if (!is_dir($path)) {
            return ['success' => false, 'error' => 'Path does not exist'];
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                $itemPath = $item->getPathname();
                if ($item->isLink() || $item->isFile()) {
                    if (!@unlink($itemPath)) {
                        return ['success' => false, 'error' => "Failed to delete file: {$itemPath}"];
                    }
                } elseif ($item->isDir()) {
                    if (!@rmdir($itemPath)) {
                        return ['success' => false, 'error' => "Failed to remove directory: {$itemPath}"];
                    }
                }
            }

            $result = @rmdir($path);
            return ['success' => $result, 'error' => $result ? null : "Failed to remove parent directory: {$path}"];
        } catch (Throwable $e) {
            $this->safeLog('warning', 'ServerDiskAgentService: failed to delete path', ['path' => $path, 'error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Vacuum systemd journal to free space without direct file deletion.
     *
     * @return array{success: bool, error: string|null}
     */
    private function vacuumSystemdJournal(): array
    {
        // Try vacuum by size (keep last 100MB)
        $cmd = 'journalctl --vacuum-size=100M 2>&1';
        $output = [];
        $returnVar = 0;
        exec($cmd, $output, $returnVar);

        if ($returnVar === 0) {
            return ['success' => true, 'error' => null];
        }

        // Fallback: try vacuum by time (keep last 7 days)
        $cmd = 'journalctl --vacuum-time=7d 2>&1';
        $output = [];
        $returnVar = 0;
        exec($cmd, $output, $returnVar);

        if ($returnVar === 0) {
            return ['success' => true, 'error' => null];
        }

        $errorOutput = implode("\n", $output);
        $this->safeLog('warning', 'ServerDiskAgentService: journalctl vacuum failed', ['output' => $errorOutput]);

        return ['success' => false, 'error' => 'journalctl vacuum failed: ' . $errorOutput];
    }

    /**
     * Never let a log stream error (e.g. root-owned log file) crash disk cleanup.
     *
     * @param array<string, mixed> $context
     */
    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::{$level}($message, $context);
        } catch (Throwable) {
            // Best-effort diagnostics only.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function summarizeCustomerPackageRetention(array $explicitProtectedPaths = []): array
    {
        $keepCount = max(1, (int) config('deployment.server_disk_agent.customer_packages_keep', 5));
        $plan = $this->planCustomerPackageRetention($explicitProtectedPaths, $keepCount);

        $kept = [];
        $protected = [];
        $prunable = [];
        $prunableBytes = 0;

        foreach ($plan as $entry) {
            $label = $entry['version'] ? ('v' . $entry['version']) : basename($entry['path']);
            match ($entry['decision']) {
                'keep_newest' => $kept[] = $label,
                'protected' => $protected[] = $label,
                default => (function () use (&$prunable, &$prunableBytes, $label, $entry): void {
                    $prunable[] = $label;
                    $prunableBytes += (int) $entry['size_bytes'];
                })(),
            };
        }

        return [
            'keep_count' => $keepCount,
            'total_packages' => count($plan),
            'kept_count' => count($kept),
            'protected_count' => count($protected),
            'prunable_count' => count($prunable),
            'prunable_bytes' => $prunableBytes,
            'kept_versions' => $kept,
            'protected_versions' => $protected,
            'prunable_versions' => $prunable,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectPrunableCustomerPackages(): array
    {
        $items = [];
        foreach ($this->planCustomerPackageRetention() as $entry) {
            if ($entry['decision'] !== 'prune') {
                continue;
            }
            $items[] = [
                'path' => $entry['path'],
                'size_bytes' => $entry['size_bytes'],
                'file_count' => $entry['file_count'],
                'reason' => 'پکیج نصب قدیمی (بیش از ۵ نسخه آخر)',
            ];
        }

        return $items;
    }

    /**
     * @param list<string> $explicitProtectedPaths
     * @return array<string, true>
     */
    private function resolveProtectedPackageSet(array $explicitProtectedPaths = [], ?string $packagesDir = null): array
    {
        $set = [];
        $addProtected = function (string $candidate) use (&$set): void {
            $normalized = $this->normalizePath($candidate);
            if ($normalized === '') {
                return;
            }
            $set[$normalized] = true;
            $real = @realpath($normalized);
            if ($real !== false) {
                $set[$this->normalizePath($real)] = true;
            }
        };

        foreach ($explicitProtectedPaths as $p) {
            if (is_string($p)) {
                $addProtected($p);
            }
        }

        foreach ((array) config('deployment.server_disk_agent.protected_package_paths', []) as $p) {
            if (is_string($p)) {
                $addProtected($p);
            }
        }

        $dir = $packagesDir !== null
            ? $this->normalizePath($packagesDir)
            : $this->normalizePath(dirname((string) config(
                'deployment.server_disk_agent.customer_packages_glob',
                '/var/www/saas-platform/storage/app/install-packages/*.zip'
            )));

        if ($dir !== '' && is_dir($dir)) {
            foreach (@scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $dir . '/' . $entry;
                if (is_link($full)) {
                    $target = @readlink($full);
                    if (is_string($target) && $target !== '') {
                        $resolved = str_starts_with($target, '/') || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:[\/\\\\]/', $target) === 1)
                            ? $target
                            : $dir . '/' . $target;
                        $addProtected($resolved);
                    }
                    $real = @realpath($full);
                    if ($real !== false) {
                        $addProtected($real);
                    }
                }

                foreach (['.lock', '.in-use', '.active'] as $suffix) {
                    if (str_ends_with($entry, '.zip' . $suffix)) {
                        $zipName = substr($entry, 0, -strlen($suffix));
                        $addProtected($dir . '/' . $zipName);
                    }
                }
            }

            foreach (['.active-package', 'active.json'] as $markerFile) {
                $markerPath = $dir . '/' . $markerFile;
                if (!is_file($markerPath)) {
                    continue;
                }
                $raw = trim((string) @file_get_contents($markerPath));
                if ($raw === '') {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    if (!empty($decoded['local_path']) && is_string($decoded['local_path'])) {
                        $addProtected($decoded['local_path']);
                    }
                    if (!empty($decoded['filename']) && is_string($decoded['filename'])) {
                        $addProtected($dir . '/' . ltrim($decoded['filename'], '/\\'));
                    }
                    if (!empty($decoded['version']) && is_string($decoded['version'])) {
                        $addProtected($dir . '/customer-site-v' . ltrim($decoded['version'], 'vV') . '.zip');
                    }
                } else {
                    $candidate = str_contains($raw, '/') || str_contains($raw, '\\')
                        ? $raw
                        : $dir . '/' . $raw;
                    $addProtected($candidate);
                }
            }
        }

        foreach ($this->readActivePackagesFromSaasPlatformDb($dir) as $dbPath) {
            $addProtected($dbPath);
        }

        return $set;
    }

    /**
     * @param array<string, true> $protectedSet
     */
    private function isProtectedPackagePath(string $path, array $protectedSet): bool
    {
        $normalized = $this->normalizePath($path);
        if (isset($protectedSet[$normalized])) {
            return true;
        }
        $real = @realpath($normalized);
        if ($real !== false && isset($protectedSet[$this->normalizePath($real)])) {
            return true;
        }

        return false;
    }

    private function extractPackageVersion(string $path): ?string
    {
        $base = basename($path);
        if (preg_match('/v?(\d+\.\d+\.\d+(?:[-+._][A-Za-z0-9.]+)?)(?=\.zip$)/i', $base, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Best-effort read-only lookup of active customer installation packages in
     * saas-platform's database so cron/scheduler runs protect is_active = 1
     * packages without needing caller hints.
     *
     * @return list<string>
     */
    private function readActivePackagesFromSaasPlatformDb(string $packagesDir): array
    {
        $envPath = (string) config('deployment.server_disk_agent.saas_platform_env_path', '');
        if ($envPath === '' || !is_file($envPath) || !is_readable($envPath)) {
            return [];
        }

        try {
            $env = [];
            foreach (@file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $env[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
            }

            $connection = strtolower((string) ($env['DB_CONNECTION'] ?? ''));
            $database = (string) ($env['DB_DATABASE'] ?? '');
            if ($connection === '' || $database === '') {
                return [];
            }

            $pdo = match ($connection) {
                'sqlite' => new PDO('sqlite:' . $database),
                'mysql', 'mariadb' => new PDO(
                    sprintf(
                        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                        $env['DB_HOST'] ?? '127.0.0.1',
                        $env['DB_PORT'] ?? '3306',
                        $database
                    ),
                    $env['DB_USERNAME'] ?? '',
                    $env['DB_PASSWORD'] ?? '',
                    [PDO::ATTR_TIMEOUT => 2]
                ),
                'pgsql' => new PDO(
                    sprintf(
                        'pgsql:host=%s;port=%s;dbname=%s',
                        $env['DB_HOST'] ?? '127.0.0.1',
                        $env['DB_PORT'] ?? '5432',
                        $database
                    ),
                    $env['DB_USERNAME'] ?? '',
                    $env['DB_PASSWORD'] ?? '',
                    [PDO::ATTR_TIMEOUT => 2]
                ),
                default => null,
            };

            if ($pdo === null) {
                return [];
            }

            $stmt = $pdo->query('SELECT version, local_path FROM customer_installation_packages WHERE is_active = 1');
            if ($stmt === false) {
                return [];
            }

            $paths = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['local_path'])) {
                    $paths[] = (string) $row['local_path'];
                }
                if (!empty($row['version']) && $packagesDir !== '') {
                    $paths[] = $packagesDir . '/customer-site-v' . ltrim((string) $row['version'], 'vV') . '.zip';
                }
            }

            return $paths;
        } catch (Throwable) {
            return [];
        }
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', trim($path));
    }
}
