<?php

namespace App\Services\Legacy;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The only door to the legacy MariaDB (alireza3_new).
 *
 * Reads go through the read-only `legacy` connection, every SELECT under
 * a per-statement time limit; writes (پرونده مشتری actions only) go
 * through the separate `legacy_write` connection inside a transaction.
 * Nothing connects while crm.legacy.enabled is false.
 */
class LegacyGateway
{
    /** MariaDB ER_STATEMENT_TIMEOUT. */
    private const TIMEOUT_ERROR = 1969;

    /** MySQL client errors: can't connect (2002, 2003), unknown host (2005), server gone (2006), connection lost (2013). */
    private const UNREACHABLE_ERRORS = [2002, 2003, 2005, 2006, 2013];

    private const UNREACHABLE_KEY = 'legacy:unreachable';

    private const UNREACHABLE_SECONDS = 30;

    public function enabled(): bool
    {
        return (bool) config('crm.legacy.enabled');
    }

    /**
     * Seconds to add to a value of the legacy DB clock (the ON UPDATE
     * columns: update_date, date_update) to get app (Tehran) time. The DB
     * session clock may be UTC while PHP-written columns are Tehran
     * (spec 01 §1.2), so it is measured, rounded to the quarter hour.
     */
    public function clockOffsetSeconds(): int
    {
        static $offset = [];
        $key = config('crm.legacy.connection', 'legacy').'|'.config('app.timezone');

        return $offset[$key] ??= (function () {
            $dbNow = $this->run(fn (ConnectionInterface $db) => $db->selectOne('SELECT CURRENT_TIMESTAMP AS t')->t);

            return (int) (round((now()->getTimestamp() - Carbon::parse((string) $dbNow, config('app.timezone'))->getTimestamp()) / 900) * 900);
        })();
    }

    /** A legacy DB-clock value (update_date, date_update) in app time. */
    public function toAppTime(mixed $dbTime): ?Carbon
    {
        return blank($dbTime) || str_starts_with((string) $dbTime, '0000')
            ? null
            : Carbon::parse((string) $dbTime, config('app.timezone'))->addSeconds($this->clockOffsetSeconds());
    }

    /** App time on the legacy DB clock, for window bounds on its ON UPDATE columns. */
    public function toDbClock(Carbon $appTime): Carbon
    {
        return $appTime->copy()->subSeconds($this->clockOffsetSeconds());
    }

    public function ensureEnabled(): void
    {
        if (! $this->enabled()) {
            throw LegacyDisabled::make();
        }
    }

    /** Start a read query on a legacy table. Run it with get()/first() below. */
    public function table(string $table): Builder
    {
        return $this->reader()->table($table);
    }

    /** @return Collection<int, object> */
    public function get(Builder $query): Collection
    {
        return collect($this->run(fn (ConnectionInterface $db) => $db->select(
            $this->limited($db, $query->toSql()),
            $query->getBindings(),
        )));
    }

    public function first(Builder $query): ?object
    {
        return $this->get((clone $query)->limit(1))->first();
    }

    /** shortcut: the schema lookup runs without max_statement_time (a metadata read); wrap it if it is ever slow. */
    public function hasTable(string $table): bool
    {
        return $this->run(fn (ConnectionInterface $db) => Schema::connection($db->getName())->hasTable($table));
    }

    /**
     * Run legacy writes in one transaction on the write connection.
     *
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $work
     * @return T
     */
    /** True when the write connection has credentials (it is deliberately unconfigured while read-only). */
    public static function writeConfigured(): bool
    {
        $c = config('database.connections.'.config('crm.legacy.write_connection', 'legacy_write'), []);

        return filled($c['username'] ?? null) && filled($c['password'] ?? null);
    }

    public function write(Closure $work): mixed
    {
        $this->ensureEnabled();

        return DB::connection(config('crm.legacy.write_connection', 'legacy_write'))->transaction($work);
    }

    private function reader(): ConnectionInterface
    {
        $this->ensureEnabled();

        return DB::connection(config('crm.legacy.connection', 'legacy'));
    }

    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $work
     * @return T
     */
    private function run(Closure $work): mixed
    {
        // Circuit breaker: while alireza3_new is known to be unreachable, fail at once instead of every
        // query on the page waiting out its own connect timeout (a page makes several legacy reads).
        if (Cache::get(self::UNREACHABLE_KEY)) {
            throw LegacyQueryTimeout::unreachable(new \RuntimeException('legacy unreachable (cached)'));
        }

        try {
            return $work($this->reader());
        } catch (QueryException $e) {
            $translated = self::translate($e);
            if ($translated instanceof LegacyQueryTimeout && $translated->getPrevious() === $e && self::isUnreachable($e)) {
                Cache::put(self::UNREACHABLE_KEY, true, self::UNREACHABLE_SECONDS);
            }

            throw $translated;
        }
    }

    private static function isUnreachable(QueryException $e): bool
    {
        return in_array((int) ($e->errorInfo[1] ?? $e->getCode()), self::UNREACHABLE_ERRORS, true);
    }

    /**
     * A statement timeout, or the server being unreachable, becomes LegacyQueryTimeout (pages show "retry",
     * jobs keep their cursor); anything else stays as it is. Unreachable used to escape as a raw QueryException
     * and turn every page that reads alireza3_new into a 500.
     */
    public static function translate(QueryException $e): \Throwable
    {
        return match (true) {
            (int) ($e->errorInfo[1] ?? 0) === self::TIMEOUT_ERROR => LegacyQueryTimeout::make($e),
            self::isUnreachable($e) => LegacyQueryTimeout::unreachable($e),
            default => $e,
        };
    }

    /** SET STATEMENT is MariaDB syntax; other drivers (sqlite tests) run the SQL as is. */
    private function limited(ConnectionInterface $db, string $sql): string
    {
        $seconds = max(1, (int) config('crm.legacy.statement_timeout_seconds', 5));

        return $db->getDriverName() === 'mariadb'
            ? "SET STATEMENT max_statement_time={$seconds} FOR {$sql}"
            : $sql;
    }
}
