<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\OrderLink;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<OrderLinkEntity>
 */
class OrderLinkCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return OrderLinkEntity::class;
    }
}
