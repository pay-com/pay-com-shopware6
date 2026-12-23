<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * Minimal logger so the core doesn't depend on psr/log, which shops often bundle at
 * conflicting versions. Never pass card data, secrets or client secrets in $context.
 */
interface Logger
{
    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void;
    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void;
    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void;
}
