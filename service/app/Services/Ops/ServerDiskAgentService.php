<?php

namespace App\Services\Ops;

use App\Models\AuditLogEntry;
use Illuminate\Support\Facades\Log;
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
    ];

    private const ALLOWED_EXACT_PATHS = [
        '/var/cache/apt/archives',
        '/var/log/journal',
        '/root/.npm',
        '/root/.cache',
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
            'protected_notice' => 'فایل‌های هسته، دیتابیس‌ها، .env و رسانه‌های فعال محافظت شده‌اند.',
            'audited_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param list<string> $categories
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    public function cleanup(array $categories, array $paths, string $actor = 'system', ?string $ipAddress = null): array
    {
        $safeCategories = array_values(array_intersect($categories, self::ALLOWED_CATEGORIES));
        $diskBefore = $this->diskStats();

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

        if ($targets === [] && $safeCategories !== []) {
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

        foreach ($targets as $target) {
            if (!file_exists($target) && !is_link($target)) {
                continue;
            }

            if (is_link($target)) {
                $skipped[] = $target;
                continue;
            }

            [$size, $files] = $this->measurePath($target);
            if ($this->deletePath($target)) {
                $deletedCount += max(1, $files);
                $reclaimedBytes += $size;
            } else {
                $skipped[] = $target;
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
            'disk_before' => $diskBefore,
            'disk_after' => $diskAfter,
        ];
    }

    public function isSafePath(string $path): bool
    {
        $normalized = $this->normalizePath($path);
        if ($normalized === '' || str_contains($normalized, '..') || preg_match('/[\x00-\x1F\x7F]/', $normalized)) {
            return false;
        }

        $isAbsolute = $normalized[0] === '/' || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:\//', $normalized) === 1);
        if (!$isAbsolute) {
            return false;
        }

        $base = basename($normalized);
        if ($base === '.env' || str_starts_with($base, '.env.')) {
            return false;
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if ($normalized === $prefix || str_starts_with($normalized, $prefix)) {
                return false;
            }
        }

        $extraRoots = array_map(
            fn ($r) => rtrim($this->normalizePath((string) $r), '/') . '/',
            (array) config('deployment.server_disk_agent.extra_allowed_roots', [])
        );

        foreach (array_merge(self::ALLOWED_ROOTS, $extraRoots) as $root) {
            if ($root !== '/' && str_starts_with($normalized, $root)) {
                return true;
            }
        }

        return in_array($normalized, self::ALLOWED_EXACT_PATHS, true);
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
                ], 'نسخه پشتیبان یا ریلیز قدیمی استقرار'),
                $this->collectNewestKept('/var/www/deployment-system/persistent/artifacts/*', 2, 'آرتیفکت قدیمی بیلد استقرار'),
                $this->collectNewestKept('/var/www/saas-platform/storage/app/install-packages/*.zip', 3, 'پکیج نصب قدیمی'),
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
                ], 'لاگ چرخیده و آرشیوشده سیستم/وب‌سرور'),
                $this->collectOlderThanDays('/opt/deployment-agent/storage/logs/*.log', 7, 'لاگ قدیمی ایجنت (بیش از ۷ روز)'),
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
            Log::debug('ServerDiskAgentService: unable to measure directory', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return [$bytes, $files];
    }

    private function deletePath(string $path): bool
    {
        if (is_file($path)) {
            return @unlink($path);
        }

        if (!is_dir($path)) {
            return false;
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
                        return false;
                    }
                } elseif ($item->isDir()) {
                    if (!@rmdir($itemPath)) {
                        return false;
                    }
                }
            }

            return @rmdir($path);
        } catch (Throwable $e) {
            Log::warning('ServerDiskAgentService: failed to delete path', ['path' => $path, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', trim($path));
    }
}
