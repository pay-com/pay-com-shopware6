<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\SavedCard;

use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * pay_com_saved_card: a card a customer saved with Pay.com. Shopware has no vault of its own. The
 * pm_ id stays on the server: the storefront and the Store API name a card by this row's id.
 */
class SavedCardDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'pay_com_saved_card';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SavedCardEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SavedCardCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('customer_id', 'customerId', CustomerDefinition::class))->addFlags(new Required()),
            (new StringField('payment_method_id', 'paymentMethodId', 64))->addFlags(new Required()),
            (new StringField('customer_reference', 'customerReference', 128))->addFlags(new Required()),
            (new StringField('environment', 'environment', 32))->addFlags(new Required()),
            new StringField('brand', 'brand', 32),
            new StringField('last4', 'last4', 4),
            new IntField('exp_month', 'expMonth'),
            new IntField('exp_year', 'expYear'),
            new ManyToOneAssociationField('customer', 'customer_id', CustomerDefinition::class, 'id', false),
        ]);
    }
}
