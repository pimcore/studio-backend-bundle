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

namespace Pimcore\Bundle\StudioBackendBundle\Updater\Adapter;

use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\Loader\TaggedIteratorAdapter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function sprintf;

/**
 * @internal
 */
#[AutoconfigureTag(TaggedIteratorAdapter::ADAPTER_TAG)]
final readonly class PublishAdapter implements UpdateAdapterInterface
{
    private const string INDEX_KEY = 'published';

    /**
     * The publish / unpublish permission is checked by the update service before anything is written.
     *
     * @throws ElementSavingFailedException
     */
    public function update(ElementInterface $element, array $data): void
    {
        // the field is nullable: missing and null both keep the current state
        $published = $data[$this->getIndexKey()] ?? null;

        // with any other task the task decides the state, and a draft must not carry the field
        $task = $data[ElementSaveServiceInterface::INDEX_TASK] ?? null;
        if ($published === null || !ElementSaveTasks::isPlainSave($task)) {
            return;
        }

        if (!$element instanceof Concrete && !$element instanceof Document) {
            return;
        }

        if ($published === $element->isPublished()) {
            return;
        }

        match ($published) {
            true => $element->setPublished(true),
            false => $this->unpublishElement($element),
            default => throw new ElementSavingFailedException(
                $element->getId(),
                sprintf(
                    'Invalid value (%s) provided for %s',
                    $published,
                    $this->getIndexKey()
                )
            )
        };
    }

    public function getIndexKey(): string
    {
        return self::INDEX_KEY;
    }

    public function supportedElementTypes(): array
    {
        return [
            ElementTypes::TYPE_DOCUMENT,
            ElementTypes::TYPE_OBJECT,
        ];
    }

    private function unpublishElement(Concrete|Document $element): void
    {
        if ($element instanceof Concrete) {
            $element->setOmitMandatoryCheck(true);
        }
        $element->setPublished(false);
    }
}
