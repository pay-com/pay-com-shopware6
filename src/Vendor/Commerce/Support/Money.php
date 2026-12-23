<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * Converts shop decimal totals to the integer minor units the API takes, without floats.
 */
final class Money
{
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'isk', 'jpy', 'kmf', 'krw', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];
    private const THREE_DECIMAL = ['bhd', 'iqd', 'jod', 'kwd', 'lyd', 'omr', 'tnd'];
    public static function exponent(string $currency): int
    {
        $currency = strtolower($currency);
        if (\in_array($currency, self::ZERO_DECIMAL, \true)) {
            return 0;
        }
        if (\in_array($currency, self::THREE_DECIMAL, \true)) {
            return 3;
        }
        return 2;
    }
    /**
     * "19.99" in USD -> 1999. Throws when the value has more precision than the currency,
     * because rounding here would charge a different amount from the order total.
     */
    public static function toMinorUnits(string $decimal, string $currency): int
    {
        $decimal = trim($decimal);
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $decimal, $matches)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a non-negative decimal amount.', $decimal));
        }
        $exponent = self::exponent($currency);
        $whole = $matches[1];
        $fraction = $matches[2] ?? '';
        // (string): on PHP 7.4 substr() returns false, not "", past the end of the string.
        $extra = (string) substr($fraction, $exponent);
        if ($extra !== '' && trim($extra, '0') !== '') {
            throw new \InvalidArgumentException(sprintf('"%s" has more decimals than %s allows (%d).', $decimal, strtoupper($currency), $exponent));
        }
        $fraction = str_pad((string) substr($fraction, 0, $exponent), $exponent, '0');
        $digits = ltrim($whole . $fraction, '0');
        if ($digits === '') {
            return 0;
        }
        if (\strlen($digits) > 15) {
            throw new \InvalidArgumentException(sprintf('"%s" is too large.', $decimal));
        }
        return (int) $digits;
    }
    /**
     * A shop total, which can carry more decimals than its currency ("1234.56" in JPY from a
     * multi-currency plugin, "1.2345" in KWD), in minor units rounded half up to the currency's
     * exponent: 1235 and 1235. String arithmetic, no floats. Platforms use the same call for the
     * session amount and for the order's amount, so the finalizer compares like with like.
     */
    public static function roundToMinorUnits(string $decimal, string $currency): int
    {
        $decimal = trim($decimal);
        if (!preg_match('/^(\d+)(?:\.(\d*))?$/', $decimal, $matches)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a non-negative decimal amount.', $decimal));
        }
        $exponent = self::exponent($currency);
        $fraction = $matches[2] ?? '';
        $roundUp = (int) substr($fraction . '0', $exponent, 1) >= 5;
        $kept = $matches[1] . ($exponent > 0 ? '.' . str_pad((string) substr($fraction, 0, $exponent), $exponent, '0') : '');
        $minor = self::toMinorUnits($kept, $currency);
        if ($roundUp) {
            if ($minor >= \PHP_INT_MAX) {
                throw new \InvalidArgumentException(sprintf('"%s" is too large.', $decimal));
            }
            ++$minor;
        }
        return $minor;
    }
    public static function fromMinorUnits(int $minor, string $currency): string
    {
        $exponent = self::exponent($currency);
        if ($exponent === 0) {
            return (string) $minor;
        }
        $sign = $minor < 0 ? '-' : '';
        $digits = str_pad((string) abs($minor), $exponent + 1, '0', \STR_PAD_LEFT);
        return $sign . substr($digits, 0, -$exponent) . '.' . substr($digits, -$exponent);
    }
}
