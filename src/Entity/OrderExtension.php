<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity;

use PayCom\Shopware\Entity\OrderLink\OrderLinkDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityExtension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/** order.payComLink, for the admin's order page. */
class OrderExtension extends EntityExtension
{
    public function extendFields(FieldCollection $collection): void
    {
        $collection->add(new OneToOneAssociationField('payComLink', 'id', 'order_id', OrderLinkDefinition::class, false));
    }

    public function getDefinitionClass(): string
    {
        return OrderDefinition::class;
    }

    public function getEntityName(): string
    {
        return 'order';
    }
}
