<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

final class NullLogger implements Logger
{
    public function info(string $message, array $context = []): void
    {
    }
    public function warning(string $message, array $context = []): void
    {
    }
    public function error(string $message, array $context = []): void
    {
    }
}
