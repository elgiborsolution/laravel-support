<?php

namespace ElgiborSolution\Support\Numbering;

use ElgiborSolution\Support\Testing\SequenceFake;
use Illuminate\Support\Facades\Facade;

/**
 * Document numbering: 'INV/{YEAR}/{MONTH}/{SEQ:4}' -> INV/2026/12/0001. See SequenceGenerator.
 *
 * @method static string next(string $format, ?string $tenant = null, ?\Carbon\CarbonInterface $date = null, array<string, string|int> $tokens = [], ?string $connection = null)
 * @method static string nextWithGaps(string $format, ?string $tenant = null, ?\Carbon\CarbonInterface $date = null, array<string, string|int> $tokens = [], ?string $connection = null)
 * @method static string peek(string $format, ?string $tenant = null, ?\Carbon\CarbonInterface $date = null, array<string, string|int> $tokens = [], ?string $connection = null)
 * @method static bool prepare(string $format, ?string $tenant = null, ?\Carbon\CarbonInterface $date = null, array<string, string|int> $tokens = [], ?string $connection = null)
 * @method static bool seed(string $format, int $lastValue, ?string $tenant = null, ?\Carbon\CarbonInterface $date = null, array<string, string|int> $tokens = [], ?string $connection = null)
 *
 * @see SequenceGenerator
 */
class Sequence extends Facade
{
    /** Swap in an in-memory counter (testing env only). */
    public static function fake(): SequenceFake
    {
        static::swap($fake = new SequenceFake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return SequenceGenerator::class;
    }
}
