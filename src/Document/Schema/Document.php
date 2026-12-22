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

namespace Pimcore\Bundle\StudioBackendBundle\Document\Schema;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Response\Element;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Response\WorkflowPermissionsAwareInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\WorkflowStatesAwareInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Schema\AdditionalAttributesInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\AdditionalAttributesTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\CustomAttributesTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\WorkflowStatesTrait;

#[Schema(
    schema: 'Document',
    title: 'Document',
    required: [
        'fullPath',
        'published',
        'type',
        'key',
        'index',
        'hasChildren',
        'hasWorkflowWithPermissions',
        'permissions',
        'isSite',
        'navigationExclude',
    ],
    type: 'object'
)]
class Document extends Element implements
    AdditionalAttributesInterface,
    WorkflowPermissionsAwareInterface,
    WorkflowStatesAwareInterface
{
    use AdditionalAttributesTrait;
    use CustomAttributesTrait;
    use WorkflowStatesTrait;

    public function __construct(
        #[Property(description: 'Full path', type: 'string', example: '/path/to/document')]
        private readonly string $fullPath,
        #[Property(description: 'Published', type: 'bool', example: false)]
        private readonly bool $published,
        #[Property(description: 'Type', type: 'string', example: 'link')]
        private readonly string $type,
        #[Property(description: 'Key', type: 'string', example: 'page.html')]
        private readonly string $key,
        #[Property(description: 'Custom index', type: 'integer', example: 0)]
        private readonly int $index,
        #[Property(description: 'Has children', type: 'bool', example: false)]
        private readonly bool $hasChildren,
        #[Property(description: 'Workflow permissions', type: 'bool', example: false)]
        private readonly bool $hasWorkflowWithPermissions,
        #[Property(ref: DocumentPermissions::class)]
        private DocumentPermissions $permissions,
        int $id,
        int $parentId,
        string $path,
        ElementIcon $icon,
        int $userOwner,
        ?int $userModification,
        ?string $locked,
        bool $isLocked,
        ?int $creationDate,
        ?int $modificationDate,
        #[Property(description: 'Is document a site', type: 'bool', example: false)]
        private readonly bool $isSite = false,
        #[Property(description: 'Exclude document from navigation', type: 'bool', example: false)]
        private readonly bool $navigationExclude = false,
    ) {
        parent::__construct(
            $id,
            $parentId,
            $path,
            $icon,
            $userOwner,
            $userModification,
            $locked,
            $isLocked,
            $creationDate,
            $modificationDate,
            ElementTypes::TYPE_DOCUMENT
        );
    }

    public function getFullPath(): string
    {
        return $this->fullPath;
    }

    public function getPublished(): bool
    {
        return $this->isPublished();
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function getHasChildren(): bool
    {
        return $this->hasChildren;
    }

    public function getHasWorkflowWithPermissions(): bool
    {
        return $this->hasWorkflowWithPermissions;
    }

    public function getPermissions(): DocumentPermissions
    {
        return $this->permissions;
    }

    public function setPermissions(DocumentPermissions $permissions): void
    {
        $this->permissions = $permissions;
    }

    public function getIsSite(): bool
    {
        return $this->isSite;
    }

    public function getNavigationExclude(): bool
    {
        return $this->navigationExclude;
    }

    public function getFilename(): string
    {
        return $this->getKey();
    }
}
