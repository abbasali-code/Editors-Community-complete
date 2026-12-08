<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class Decimal
{
    /**
     * Compare non-negative decimal amounts exactly, without converting to float.
     * Supported precision is up to 13 integer digits and 2 fractional digits.
     */
    public static function compare(string $left, string $right): int
    {
        [$leftWhole, $leftFraction] = self::parts($left);
        [$rightWhole, $rightFraction] = self::parts($right);

        if (strlen($leftWhole) !== strlen($rightWhole)) {
            return strlen($leftWhole) <=> strlen($rightWhole);
        }

        $wholeComparison = strcmp($leftWhole, $rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison <=> 0;
        }

        return strcmp($leftFraction, $rightFraction) <=> 0;
    }

    /**
     * @return array{string,string}
     */
    private static function parts(string $value): array
    {
        $value = trim($value);
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Invalid decimal amount.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = str_pad($fraction, 2, '0');

        return [$whole, $fraction];
    }
}
