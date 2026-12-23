<?php

declare(strict_types=1);

namespace PayCom\Shopware\Support;

class TooManySessions extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Too many payment attempts. Please wait a few minutes and try again.');
    }
}
