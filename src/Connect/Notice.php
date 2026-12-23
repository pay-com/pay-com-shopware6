<?php

declare(strict_types=1);

namespace PayCom\Shopware\Connect;

/** What the admin is told after connecting, disconnecting or saving a key. */
final class Notice
{
    public function __construct(public readonly string $type, public readonly string $message)
    {
    }

    /** @return array{type: string, message: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'message' => $this->message];
    }
}
