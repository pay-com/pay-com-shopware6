<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\SavedCard;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<SavedCardEntity>
 */
class SavedCardCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return SavedCardEntity::class;
    }
}
