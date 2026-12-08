<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Retry wrapper for SQLite write contention.
 *
 * The Hub runs on SQLite with WAL: one writer at a time. A DEFERRED
 * transaction that reads first and writes later has to upgrade its lock;
 * when another writer commits in between, SQLite rejects the upgrade with
 * SQLITE_BUSY immediately and `busy_timeout` does not apply. The connection
 * therefore uses transaction_mode=IMMEDIATE (config/database.php), so the
 * write lock is taken at BEGIN and ordinary busy_timeout waiting applies.
 *
 * This helper covers the remaining windows: a BEGIN that still times out,
 * and a lock held longer than busy_timeout. Each attempt runs in its own
 * transaction, so a failed attempt is rolled back before retrying.
 */
final class ConcurrencyRetry
{
    public const DEFAULT_ATTEMPTS = 4;

    private const BASE_BACKOFF_MS = 20;

    /**
     * Run the callback inside a transaction, retrying transient lock
     * failures. Nested calls (an already-open transaction) execute the
     * callback directly: retrying a savepoint could commit a partially
     * applied outer transaction.
     */
    public static function transaction(Closure $callback, int $attempts = self::DEFAULT_ATTEMPTS): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        return self::run(fn () => DB::transaction($callback), $attempts);
    }

    /**
     * Retry a non-transactional unit of work that must not surface a
     * transient lock as an HTTP 5xx. The callback must be safe to repeat.
     */
    public static function run(Closure $callback, int $attempts = self::DEFAULT_ATTEMPTS): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (Throwable $e) {
                if ($attempt >= $attempts || !self::isTransientLock($e)) {
                    throw $e;
                }

                usleep(self::BASE_BACKOFF_MS * 1000 * $attempt + random_int(0, 15_000));
            }
        }
    }

    public static function isTransientLock(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (Str::contains($cause->getMessage(), [
                'database is locked',
                'database table is locked',
                'database schema is locked',
                'database is busy',
                'The database file is locked',
                'A table in the database is locked',
            ])) {
                return true;
            }
        }

        return false;
    }
}
