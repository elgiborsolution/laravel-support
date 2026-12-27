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

    private const VALUE = '/^[A-Za-z0-9._-]{1,32}$/';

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
        if ($db->transactionLevel() === 0) {
            throw new SequenceOutsideTransactionException('Sequence::next() must run inside a transaction on connection ['.$db->getName().']; use nextWithGaps() to accept gaps.');
        }

        return $this->build($format, $tenant, $date, $tokens, fn (string $t, string $key) => $this->increment($db, $t, $key));
    }

    /**
     * The next number in its own short transaction (retried on deadlock). Numbers taken by callers whose
     * later work fails are lost, so the series may have gaps.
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
            ->table(self::TABLE)->where('tenant', $t)->where('key', $key)->value('last_value'));
    }

    /**
     * Continue after numbers issued before (migration): the next number is $lastValue + 1. Never lowers a counter.
     *
     * @param  array<string, string|int>  $tokens
     */
    public function seed(string $format, int $lastValue, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): void
    {
        if ($lastValue < 0) {
            throw new InvalidArgumentException('Sequence seed value must be >= 0.');
        }
        $db = $this->connection($connection);
        $this->build($format, $tenant, $date, $tokens, function (string $t, string $key) use ($db, $lastValue) {
            $db->transaction(function () use ($db, $t, $key, $lastValue) {
                $now = now();
                $db->table(self::TABLE)->insertOrIgnore(['tenant' => $t, 'key' => $key, 'last_value' => $lastValue, 'created_at' => $now, 'updated_at' => $now]);
                $db->table(self::TABLE)->where('tenant', $t)->where('key', $key)->where('last_value', '<', $lastValue)
                    ->update(['last_value' => $lastValue, 'updated_at' => $now]);
            });

            return $lastValue;
        });
    }

    /**
     * One statement per number (MySQL: plus SELECT LAST_INSERT_ID() after an update). The first insert starts at 1.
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
                $rows = $db->affectingStatement("$insert on duplicate key update $v = last_insert_id($v + 1), $u = ?", [$tenant, $key, $now, $now, $now]);

                // 1 = inserted (value 1); 2 = updated, LAST_INSERT_ID() holds the new value on this connection.
                // (LAST_INSERT_ID(1) in VALUES would be overwritten by the generated id.)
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
                $seq = [$m[0], $width === '' ? 4 : (int) $width];
                if ($seq[1] < 1 || $seq[1] > 20) {
                    throw new InvalidArgumentException('Sequence {SEQ:n} width must be 1-20.');
                }

                return $m[0];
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
        $tenant ??= app(TenantResolver::class)->current() ?? '';
        if (strlen($tenant) > 64) {
            throw new InvalidArgumentException('Sequence tenant key is longer than 64 bytes.');
        }

        // Grows past the width instead of wrapping.
        return str_replace($seq[0], str_pad((string) $value($tenant, $key), $seq[1], '0', STR_PAD_LEFT), $key);
    }

    protected function connection(?string $name): Connection
    {
        /** @var Connection */
        return $this->db->connection($name);
    }
}
