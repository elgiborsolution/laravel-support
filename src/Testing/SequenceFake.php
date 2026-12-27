<?php

namespace ElgiborSolution\Support\Testing;

use Carbon\CarbonInterface;
use ElgiborSolution\Support\Numbering\SequenceGenerator;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;
use PHPUnit\Framework\Assert;

/** In-memory Sequence (Sequence::fake()): same formats and validation, no database, no transaction needed. */
class SequenceFake extends SequenceGenerator
{
    /** @var array<string, int> "tenant\0key" => last value */
    private array $counters = [];

    /** @var list<string> */
    private array $issued = [];

    public function __construct()
    {
        if (! app()->environment('testing')) {
            throw new LogicException('SequenceFake is for tests only.');
        }
        parent::__construct(app(ConnectionResolverInterface::class));
    }

    public function next(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        return $this->issued[] = $this->build($format, $tenant, $date, $tokens, fn (string $t, string $key) => $this->counters[$t."\0".$key] = ($this->counters[$t."\0".$key] ?? 0) + 1);
    }

    public function nextWithGaps(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        return $this->next($format, $tenant, $date, $tokens, $connection);
    }

    public function peek(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string
    {
        return $this->build($format, $tenant, $date, $tokens, fn (string $t, string $key) => ($this->counters[$t."\0".$key] ?? 0) + 1);
    }

    public function prepare(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): bool
    {
        $created = false;
        $this->build($format, $tenant, $date, $tokens, function (string $t, string $key) use (&$created) {
            $created = ! isset($this->counters[$t."\0".$key]);

            return $this->counters[$t."\0".$key] ??= 0;
        });

        return $created;
    }

    public function seed(string $format, int $lastValue, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): bool
    {
        $changed = false;
        $this->build($format, $tenant, $date, $tokens, function (string $t, string $key) use ($lastValue, &$changed) {
            $changed = ! isset($this->counters[$t."\0".$key]) || $this->counters[$t."\0".$key] < $lastValue;

            return $this->counters[$t."\0".$key] = max($this->counters[$t."\0".$key] ?? 0, $lastValue);
        });

        return $changed;
    }

    /** @return list<string> numbers issued so far */
    public function issued(): array
    {
        return $this->issued;
    }

    public function assertIssued(string $number): void
    {
        Assert::assertContains($number, $this->issued, "Number [$number] was not issued.");
    }
}
