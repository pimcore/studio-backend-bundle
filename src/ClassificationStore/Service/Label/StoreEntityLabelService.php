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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\EntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabelsParameters;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function count;
use function sprintf;

/**
 * @internal
 */
final readonly class StoreEntityLabelService implements StoreEntityLabelServiceInterface
{
    /**
     * One page of a grid, with room for the largest page size the listings offer. The bound is here
     * rather than on the statement because an unbounded id list is the one way this read stops
     * being a page.
     */
    public const int MAX_ENTITIES = 500;

    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private LabelEntityResolverInterface $entityResolver,
        private EntityLabelReaderInterface $entityLabelReader,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getEntityLabels(
        int $storeId,
        string $entityType,
        StoreEntityLabelsParameters $parameters,
    ): StoreEntityLabels {
        $type = $this->entityResolver->resolveType($entityType);

        if ($type === LabelEntityType::Store) {
            throw new InvalidArgumentException(
                'A store is a single entity and has no listing; read its labels through the entity endpoint.'
            );
        }

        // asked first, so a store that is not there is a 404 rather than a page holding nothing
        $this->storeRepository->getById($storeId);

        $entityIds = $parameters->getEntityIds();

        if (count($entityIds) > self::MAX_ENTITIES) {
            throw new InvalidArgumentException(sprintf(
                'A single read answers at most %d entities, %d were asked for.',
                self::MAX_ENTITIES,
                count($entityIds)
            ));
        }

        return new StoreEntityLabels(
            $storeId,
            $type->value,
            $this->items($storeId, $type, $entityIds)
        );
    }

    /**
     * @param int[] $entityIds
     *
     * @return EntityLabels[]
     */
    private function items(int $storeId, LabelEntityType $type, array $entityIds): array
    {
        $items = [];

        foreach ($this->entityLabelReader->getByEntities($storeId, $type, $entityIds) as $entityId => $labels) {
            $items[] = new EntityLabels($type->value, $entityId, $labels);
        }

        return $items;
    }
}
