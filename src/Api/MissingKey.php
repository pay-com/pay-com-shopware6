<?php

declare(strict_types=1);

namespace PayCom\Shopware\Api;

/** The sales channel has no Pay.com key for the environment it pays in. */
class MissingKey extends \RuntimeException
{
    public function __construct(public readonly string $environment)
    {
        parent::__construct(\sprintf('Pay.com has no %s API key for this sales channel.', $environment));
    }
}
