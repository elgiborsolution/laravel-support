<?php

namespace ElgiborSolution\Support\Payments;

use InvalidArgumentException;

/** Normalises a paid amount to the PaymentReceived format: non-negative decimal string with exactly two decimals. */
final class Amount
{
    /**
     * "150000" -> "150000.00", "1.5" -> "1.50", "1.500" -> "1.50". Rejects floats, signs, exponents,
     * separators and any non-zero digit beyond two decimals ("1.234"), so money is never silently rounded.
     */
    public static function normalize(string|int $value): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m)) {
            throw new InvalidArgumentException("Invalid amount [{$value}]: expected a non-negative decimal string.");
        }

        $fraction = $m[2] ?? '';
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            throw new InvalidArgumentException("Invalid amount [{$value}]: more than two decimals.");
        }

        $integer = ltrim($m[1], '0');

        return ($integer === '' ? '0' : $integer).'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
