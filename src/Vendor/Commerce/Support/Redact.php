<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * Takes saved payment method and token ids out of text that goes into logs or order notes, for
 * example an API error message that names the payment method it refused.
 */
final class Redact
{
    public static function text(string $text): string
    {
        return (string) preg_replace('/\b(pm|tok)_[A-Za-z0-9_]+/', '$1_…', $text);
    }
}
