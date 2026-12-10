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

namespace Pimcore\Bundle\StudioBackendBundle\Perspective\Schema;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\WidgetTypes;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;

/**
 * @internal
 */
#[Schema(
    title: 'Element Tree Widget',
    required: [
        'contextPermissions',
        'elementType',
        'rootFolder',
        'showRoot',
        'classes',
        'pql',
        'pageSize',
        'isWriteable',
    ],
    type: 'object'
)]
final class ElementTreeWidgetConfig extends WidgetConfig
{
    public function __construct(
        string $id,
        string $name,
        #[Property(
            description: 'Context Permissions',
            type: 'object',
            example: [
                'add' => true,
                'addFolder' => true,
                'changeChildrenSortBy' => true,
                'copy' => true,
                'cut' => true,
                'delete' => true,
                'lock' => true,
                'lockAndPropagate' => true,
                'paste' => true,
                'publish' => true,
                'refresh' => true,
                'rename' => true,
                'searchAndMove' => true,
                'unlock' => true,
                'unlockAndPropagate' => true,
                'unpublish' => true,
            ]
        )]
        private readonly array $contextPermissions,
        ElementIcon $icon,
        #[Property(description: 'Element Type', type: 'string', example: ElementTypes::TYPE_DATA_OBJECT)]
        private readonly string $elementType = ElementTypes::TYPE_DATA_OBJECT,
        #[Property(ref: RelatedElementData::class, description: 'Data of root folder element', type: 'object')]
        private readonly RelatedElementData $rootFolder = new RelatedElementData(
            1,
            ElementTypes::TYPE_OBJECT,
            ElementTypes::TYPE_FOLDER,
            '/',
            null
        ),
        #[Property(description: 'Show Root', type: 'bool', example: false)]
        private readonly bool $showRoot = false,
        #[Property(description: 'Classes', type: 'object', example: ['CAR'])]
        private readonly array $classes = [],
        #[Property(description: 'PQL', type: 'string', example: null, nullable: true)]
        private readonly ?string $pql = null,
        #[Property(description: 'Page size', type: 'int', example: 20, nullable: true)]
        private readonly ?int $pageSize = null,
        #[Property(description: 'Is Writeable', type: 'bool', example: true)]
        private readonly bool $isWriteable = true,
    ) {
        parent::__construct($id, $name, WidgetTypes::ELEMENT_TREE->value, $icon);
    }

    public function getElementType(): string
    {
        return $this->elementType;
    }

    public function getRootFolder(): RelatedElementData
    {
        return $this->rootFolder;
    }

    public function isShowRoot(): bool
    {
        return $this->showRoot;
    }

    public function getClasses(): array
    {
        return $this->classes;
    }

    public function getPql(): ?string
    {
        return $this->pql;
    }

    public function getPageSize(): ?int
    {
        return $this->pageSize;
    }

    public function getContextPermissions(): array
    {
        return $this->contextPermissions;
    }

    public function getIsWriteable(): bool
    {
        return $this->isWriteable;
    }

    /**
     * Kept beside getIsWriteable(): it serializes as `writeable`, which existing API clients read.
     */
    public function isWriteable(): bool
    {
        return $this->getIsWriteable();
    }
}
