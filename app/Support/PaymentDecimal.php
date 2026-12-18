<?php

namespace App\Support;

/** Nonnegative DECIMAL(15,4) amounts, represented as integer ten-thousandths. */
final class PaymentDecimal
{
    private const MAX_UNITS = 999999999999999;

    public static function units(mixed $value): ?int
    {
        if (PHP_INT_SIZE < 8) {
            throw new \LogicException('Payment arithmetic requires 64-bit PHP.');
        }
        if (is_float($value)) {
            // JSON numeric inputs and SQLite numeric columns may already be floats.
            // Convert their shortest round-trip decimal representation, never round.
            if (!is_finite($value) || (string) ini_get('serialize_precision') !== '-1') {
                return null;
            }
            $value = json_encode($value, JSON_THROW_ON_ERROR);
        } elseif (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || strlen($value) > 128 ||
            preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', $value, $parts) !== 1) {
            return null;
        }
        $whole = ltrim($parts[1], '0');
        $fraction = rtrim($parts[2] ?? '', '0');
        if (strlen($whole) > 11 || strlen($fraction) > 4) {
            return null;
        }
        return (int) $whole * 10000 + (int) str_pad($fraction, 4, '0');
    }

    public static function format(int $units): string
    {
        if ($units < 0 || $units > self::MAX_UNITS) {
            throw new \InvalidArgumentException('Payment amount outside DECIMAL(15,4).');
        }
        return intdiv($units, 10000).'.'.str_pad((string) ($units % 10000), 4, '0', STR_PAD_LEFT);
    }
}
