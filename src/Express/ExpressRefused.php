<?php

declare(strict_types=1);

namespace PayCom\Shopware\Express;

/**
 * Express checkout can't go on. The snippet key is shown in the storefront's language (in the wallet
 * sheet or next to the buttons); the message is the Store API's English answer. Neither carries the
 * shopper's details.
 */
class ExpressRefused extends \RuntimeException
{
    public function __construct(public readonly string $snippet, string $message)
    {
        parent::__construct($message);
    }
}
