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

use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\EntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelsUpdate;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * @internal
 */
final readonly class LabelService implements LabelServiceInterface
{
    public function __construct(
        private LabelEntityResolverInterface $entityResolver,
        private LabelStorageInterface $labelStorage,
        private Connection $connection,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getLabels(string $entityType, int $entityId): EntityLabels
    {
        return $this->currentLabels($this->resolve($entityType, $entityId), $entityId);
    }

    /**
     * {@inheritdoc}
     */
    public function updateLabels(string $entityType, int $entityId, LabelsUpdate $parameters): EntityLabels
    {
        $type = $this->resolve($entityType, $entityId);
        $entries = $parameters->getLabels();

        // one unit of work, so a refused entry leaves the entries before it unapplied
        $this->connection->transactional(function () use ($type, $entityId, $entries): void {
            foreach ($entries as $entry) {
                // an entry carrying no text is handed on as it stands; the storage is the one place
                // that decides a row with nothing in it is no row
                $this->labelStorage->write(
                    $type,
                    $entityId,
                    $entry->getLanguage(),
                    $entry->getTitle(),
                    $entry->getDescription()
                );
            }
        });

        return $this->currentLabels($type, $entityId);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteLabel(string $entityType, int $entityId, string $language): void
    {
        $this->labelStorage->remove($this->resolve($entityType, $entityId), $entityId, $language);
    }

    /**
     * The type the path names, with the entity it addresses confirmed to exist.
     */
    private function resolve(string $entityType, int $entityId): LabelEntityType
    {
        $type = $this->entityResolver->resolveType($entityType);
        $this->entityResolver->resolveEntity($type, $entityId);

        return $type;
    }

    private function currentLabels(LabelEntityType $type, int $entityId): EntityLabels
    {
        $details = [];

        foreach ($this->labelStorage->getByEntity($type, $entityId) as $label) {
            $details[] = self::detail($label);
        }

        return new EntityLabels($type->value, $entityId, $details);
    }

    private static function detail(Label $label): LabelDetail
    {
        return new LabelDetail($label->getLanguage(), $label->getTitle(), $label->getDescription());
    }
}
