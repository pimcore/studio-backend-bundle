<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\GroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_column;
use function implode;
use function sprintf;

/**
 * @internal
 */
final readonly class LabelEntityResolver implements LabelEntityResolverInterface
{
    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private CollectionRepositoryInterface $collectionRepository,
        private GroupRepositoryInterface $groupRepository,
        private SubGroupRepositoryInterface $subGroupRepository,
        private KeyRepositoryInterface $keyRepository,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolveType(string $entityType): LabelEntityType
    {
        $resolved = LabelEntityType::tryFrom($entityType);

        if ($resolved === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown classification store entity type "%s", expected one of: %s.',
                $entityType,
                implode(', ', array_column(LabelEntityType::cases(), 'value'))
            ));
        }

        return $resolved;
    }

    /**
     * {@inheritdoc}
     */
    public function resolveEntity(
        LabelEntityType $entityType,
        int $entityId
    ): StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig {
        return match ($entityType) {
            LabelEntityType::Store => $this->storeRepository->getById($entityId),
            LabelEntityType::Collection => $this->collectionRepository->getById($entityId),
            LabelEntityType::Group => $this->groupRepository->getById($entityId),
            LabelEntityType::SubGroup => $this->subGroupRepository->getById($entityId),
            LabelEntityType::Key => $this->keyRepository->getById($entityId),
        };
    }
}
