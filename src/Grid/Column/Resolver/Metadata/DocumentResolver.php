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

namespace Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\Metadata;

use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ExportResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\StudioElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Trait\ColumnDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Trait\Metadata\CoreLocalizedValueTrait;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Trait\Metadata\LocalizedValueTrait;
use Pimcore\Bundle\StudioBackendBundle\Response\StudioElementInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class DocumentResolver implements
    ColumnResolverInterface,
    StudioElementColumnResolverInterface,
    ExportResolverInterface
{
    use ColumnDataTrait;
    use LocalizedValueTrait;
    use CoreLocalizedValueTrait;

    public function __construct(
        private readonly DocumentServiceInterface $documentService
    ) {
    }

    public function resolveForExport(Column $column, ElementInterface $element, UserInterface $user): ColumnData
    {
        $asset = $this->getCoreLocalizedValue($column, $element);

        // GHSA-pg5f-74vr-w237: never export the path of a target the export user may not view
        if (
            !$asset instanceof Document ||
            !$user instanceof User ||
            !$asset->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)
        ) {
            return $this->getColumnData($column, null, $this->getType());
        }

        return $this->getColumnData($column, $asset->getFullPath(), $this->getType());
    }

    public function resolveForStudioElement(Column $column, StudioElementInterface $element): ColumnData
    {
        $document = $this->getLocalizedValue($column, $element);

        if (!isset($document['document'])) {
            return $this->getColumnData($column, null, $this->getType());
        }

        try {
            $relatedDocument = $this->documentService->getDocument(
                reset($document['document']),
                false,
                false
            );
        } catch (ForbiddenException|NotFoundException) {
            return $this->getColumnData($column, null, $this->getType());
        }

        return $this->getColumnData(
            $column,
            [
                'id' => $relatedDocument->getId(),
                'fullPath' => $relatedDocument->getFullPath(),
                'subtype' => $relatedDocument->getType(),
                'type' => 'document',
                'isPublished' => $relatedDocument->isPublished(),
            ],
            $this->getType()
        );
    }

    public function getType(): string
    {
        return ColumnType::METADATA_DOCUMENT->value;
    }

    public function supportedElementTypes(): array
    {
        return [
            ElementTypes::TYPE_ASSET,
        ];
    }
}
