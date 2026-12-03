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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelText;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\TransferLabelReaderInterface;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function array_key_exists;

/**
 * The two label tables as two arrays, so an export can be driven without a database.
 *
 * @internal
 */
final class InMemoryTransferLabelReader implements TransferLabelReaderInterface
{
    /**
     * @var array<string, array<int, list<ArtifactLabelText>>>
     */
    private array $labels = [];

    /**
     * @var array<int, array<string, array<string, string>>>
     */
    private array $optionLabels = [];

    public function write(LabelEntityType $entityType, int $entityId, ArtifactLabelText $label): void
    {
        $this->labels[$entityType->value][$entityId][] = $label;
    }

    public function writeOptionLabel(int $keyId, string $optionValue, string $language, string $label): void
    {
        $this->optionLabels[$keyId][$optionValue][$language] = $label;
    }

    /**
     * {@inheritdoc}
     */
    public function readEntityLabels(LabelEntityType $entityType, array $entityIds): array
    {
        $read = [];
        foreach ($entityIds as $entityId) {
            if (array_key_exists($entityId, $this->labels[$entityType->value] ?? [])) {
                $read[$entityId] = $this->labels[$entityType->value][$entityId];
            }
        }

        return $read;
    }

    /**
     * {@inheritdoc}
     */
    public function readOptionLabels(array $keyIds): array
    {
        $read = [];
        foreach ($keyIds as $keyId) {
            if (array_key_exists($keyId, $this->optionLabels)) {
                $read[$keyId] = $this->optionLabels[$keyId];
            }
        }

        return $read;
    }
}
