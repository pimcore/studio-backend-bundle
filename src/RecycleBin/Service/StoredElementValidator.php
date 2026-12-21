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

namespace Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service;

use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use function sprintf;

/**
 * @internal
 */
final readonly class StoredElementValidator implements StoredElementValidatorInterface
{
    public function __construct(
        private ElementServiceInterface $elementService
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function validateNoLongerExists(int $itemId, string $elementType, ElementInterface $element): void
    {
        $elementId = $element->getId();
        if ($elementId !== null && $this->elementExists($elementType, $elementId)) {
            throw new EnvironmentException(
                sprintf(
                    'Recycle bin item %s cannot be restored, because element %s still exists',
                    $itemId,
                    $elementId
                ),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE->value
            );
        }

        foreach ($this->getStoredChildren($element) as $child) {
            $this->validateNoLongerExists($itemId, $elementType, $child);
        }
    }

    private function elementExists(string $elementType, int $elementId): bool
    {
        try {
            $this->elementService->getElementById($elementType, $elementId);
        } catch (NotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * Same children as restored by the core recycle bin item.
     *
     * @return iterable<ElementInterface>
     */
    private function getStoredChildren(ElementInterface $element): iterable
    {
        return match (true) {
            $element instanceof AbstractObject => $element->getChildren(DataObject::$types, true),
            $element instanceof Document => $element->getChildren(true),
            $element instanceof Asset => $element->getChildren(),
            default => [],
        };
    }
}
