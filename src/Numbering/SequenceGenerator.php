<?php

namespace ElgiborSolution\Support\Numbering;

use Carbon\CarbonInterface;
use Closure;
use ElgiborSolution\Support\Exceptions\SequenceOutsideTransactionException;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use LogicException;

/**
 * Gapless per-(tenant, key) counters in `elgibor_sequences`, one atomic upsert per number.
 * The key is the format with date and custom tokens filled in and {SEQ} kept, so 'INV/{YEAR}/{MONTH}/{SEQ}'
 * restarts every month. The upsert's row lock is held until commit: a rollback releases the number.
 */
class SequenceGenerator
{
    public const TABLE = 'elgibor_sequences';

    private const TOKEN = '/\{([A-Z][A-Z0-9_]*)(?::(\d+))?\}/';

    private const VALUE = '/^[A-Za-z0-9._-]{1,32}\z/';

    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * The next number. Must run inside a transaction on $connection.
     *
     * @param  array<string, string|int>  $tokens  custom tokens, e.g. ['BRANCH' => 'JKT']
     *
     * @throws SequenceOutsideTransactionException
     * @throws InvalidArgumentException invalid format, token value or tenant key
     */
    public function next(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        $db = $this->connection($connection);
        // The PDO check also catches an implicit commit (DDL) inside a Laravel transaction.
        if (! $db->getPdo()->inTransaction()) {
            throw new SequenceOutsideTransactionException('Sequence::next() must run inside a transaction on connection ['.$db->getName().']; use nextWithGaps() to accept gaps.');
        }

        return $this->build($format, $tenant, $date, $tokens, fn (string $t, string $key) => $this->increment($db, $t, $key));
    }

    /**
     * next() wrapped in DB::transaction (3 attempts on deadlock). Outside a transaction it commits at once, so a
     * caller whose later work fails loses the number (gaps). Inside an open transaction it joins it as a savepoint
     * and is exactly as gapless as next() in that outer transaction.
     *
     * @param  array<string, string|int>  $tokens
     */
    public function nextWithGaps(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        return $this->connection($connection)->transaction(fn () => $this->next($format, $tenant, $date, $tokens, $connection), 3);
    }

    /**
     * The number next() would return now, without taking it (UI preview; another caller may take it first).
     *
     * @param  array<string, string|int>  $tokens
     */
    public function peek(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        return $this->build($format, $tenant, $date, $tokens, fn (string $t, string $key) => 1 + (int) $this->connection($connection)
            ->table(self::TABLE)->useWritePdo()->where('tenant', $t)->where('key', $key)->value('last_value'));
    }

    /**
     * Create the counter row (value 0) if missing, e.g. from the scheduler for next month's keys. Idempotent.
     * Must run outside a transaction (MySQL: INSERT IGNORE inside one keeps a shared lock that deadlocks with the
     * next() that follows). Returns whether the row was created.
     *
     * @param  array<string, string|int>  $tokens
     */
    public function prepare(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): bool
    {
        $db = $this->connection($connection);
        if ($db->getPdo()->inTransaction()) {
            throw new LogicException('Sequence::prepare() must run outside a transaction.');
        }
        $created = false;
        $this->build($format, $tenant, $date, $tokens, function (string $t, string $key) use ($db, &$created) {
            $now = now();
            $created = $db->table(self::TABLE)->insertOrIgnore(['tenant' => $t, 'key' => $key, 'last_value' => 0, 'created_at' => $now, 'updated_at' => $now]) > 0;

            return 0;
        });

        return $created;
    }

    /**
     * Continue after numbers issued before (migration): the next number is $lastValue + 1. Never lowers a counter.
     * Run it outside the app's transactions (deploy/migration step), like prepare(). Returns whether the counter changed.
     *
     * @param  array<string, string|int>  $tokens
     */
    public function seed(string $format, int $lastValue, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): bool
    {
        if ($lastValue < 0) {
            throw new InvalidArgumentException('Sequence seed value must be >= 0.');
        }
        $db = $this->connection($connection);
        $changed = false;
        $this->build($format, $tenant, $date, $tokens, function (string $t, string $key) use ($db, $lastValue, &$changed) {
            $changed = $db->transaction(function () use ($db, $t, $key, $lastValue) {
                $now = now();
                $inserted = $db->table(self::TABLE)->insertOrIgnore(['tenant' => $t, 'key' => $key, 'last_value' => $lastValue, 'created_at' => $now, 'updated_at' => $now]);

                return $inserted > 0 || $db->table(self::TABLE)->where('tenant', $t)->where('key', $key)->where('last_value', '<', $lastValue)
                    ->update(['last_value' => $lastValue, 'updated_at' => $now]) > 0;
            });

            return $lastValue;
        });

        return $changed;
    }

    /**
     * One upsert per number; MySQL/MariaDB add SELECT LAST_INSERT_ID() after an update. The first number is 1.
     */
    protected function increment(Connection $db, string $tenant, string $key): int
    {
        $grammar = $db->getQueryGrammar();
        $table = $grammar->wrapTable(self::TABLE);
        [$t, $k, $v, $c, $u] = array_map(fn ($column) => $grammar->wrap($column), ['tenant', 'key', 'last_value', 'created_at', 'updated_at']);
        $now = now();
        $insert = "insert into $table ($t, $k, $v, $c, $u) values (?, ?, 1, ?, ?)";

        switch ($db->getDriverName()) {
            case 'mysql':
            case 'mariadb':
                // Upsert first: with (tenant, key) as the only unique key an existing row takes just its record lock.
                // (An UPDATE-first that misses takes a gap lock, and two callers on one new key then deadlock.)
                $rows = $db->affectingStatement("$insert on duplicate key update $v = last_insert_id($v + 1), $u = ?", [$tenant, $key, $now, $now, $now]);

                // 1 = inserted (value 1); 2 = updated, LAST_INSERT_ID() holds the new value on this connection.
                return $rows === 1 ? 1 : (int) $db->selectOne('select last_insert_id() as v', [], false)->v;
            case 'pgsql':
            case 'sqlite': // 3.35+ (RETURNING)
                return (int) $db->selectOne("$insert on conflict ($t, $k) do update set $v = $table.$v + 1, $u = excluded.$u returning $v", [$tenant, $key, $now, $now], false)->last_value;
            default:
                throw new LogicException('Sequence supports mysql, mariadb, pgsql and sqlite, not ['.$db->getDriverName().'].');
        }
    }

    /**
     * Validate, build the counter key, get the value from $value(tenant, key) and render the number.
     *
     * @param  array<string, string|int>  $tokens
     * @param  Closure(string, string): int  $value
     */
    protected function build(string $format, ?string $tenant, ?CarbonInterface $date, array $tokens, Closure $value): string
    {
        $date ??= now();
        $builtIn = ['YEAR' => $date->format('Y'), 'YY' => $date->format('y'), 'MONTH' => $date->format('m'), 'DAY' => $date->format('d')];
        foreach ($tokens as $name => $token) {
            if (isset($builtIn[$name]) || $name === 'SEQ') {
                throw new InvalidArgumentException("Sequence token {{$name}} is built in.");
            }
            if (! preg_match(self::VALUE, (string) $token)) {
                throw new InvalidArgumentException("Sequence token {{$name}} must match [A-Za-z0-9._-]{1,32}.");
            }
        }

        $seq = null;
        $key = preg_replace_callback(self::TOKEN, function (array $m) use ($builtIn, $tokens, &$seq) {
            $width = $m[2] ?? '';
            if ($m[1] === 'SEQ') {
                if ($seq !== null) {
                    throw new InvalidArgumentException('Sequence format must contain {SEQ} once.');
                }
                $seq = $width === '' ? 4 : (int) $width;
                if ($seq < 1 || $seq > 20) {
                    throw new InvalidArgumentException('Sequence {SEQ:n} width must be 1-20.');
                }

                return '{SEQ}'; // the width is not part of the key: {SEQ} and {SEQ:n} share one counter
            }
            if ($width !== '') {
                throw new InvalidArgumentException("Sequence token {{$m[1]}} takes no width.");
            }

            return (string) ($builtIn[$m[1]] ?? $tokens[$m[1]] ?? throw new InvalidArgumentException("Sequence token {{$m[1]}} has no value."));
        }, $format);

        if ($seq === null) {
            throw new InvalidArgumentException('Sequence format must contain {SEQ} or {SEQ:n}.');
        }
        if (strlen($key) > 191) {
            throw new InvalidArgumentException('Sequence key is longer than 191 bytes.');
        }
        if ($tenant === null) {
            $tenant = app(TenantResolver::class)->current();
            if ($tenant === null && config('elgibor.numbering.require_tenant', false)) {
                throw new LogicException('Sequence needs a tenant (elgibor.numbering.require_tenant): pass $tenant or run inside TenantResolver::runAs().');
            }
            $tenant ??= '';
        }
        if (strlen($tenant) > 64) {
            throw new InvalidArgumentException('Sequence tenant key is longer than 64 bytes.');
        }

        // Grows past the width instead of wrapping.
        return str_replace('{SEQ}', str_pad((string) $value($tenant, $key), $seq, '0', STR_PAD_LEFT), $key);
    }

    protected function connection(?string $name): Connection
    {
        /** @var Connection */
        return $this->db->connection($name);
    }
}
