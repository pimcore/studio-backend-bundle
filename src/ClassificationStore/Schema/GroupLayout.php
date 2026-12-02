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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema;

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Util\Schema\AdditionalAttributesInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\AdditionalAttributesTrait;

#[Schema(
    title: 'Classification Store Group Layout',
    required: [
        'id',
        'name',
        'description',
        'keys',
    ],
    type: 'object'
)]
final class GroupLayout implements AdditionalAttributesInterface
{
    use AdditionalAttributesTrait;

    public function __construct(
        #[Property(description: 'ID', type: 'integer', example: 42)]
        private readonly int $id,
        #[Property(description: 'Name', type: 'string', example: 'value')]
        private readonly string $name,
        #[Property(description: 'Description', type: 'string', example: 'value', nullable: true)]
        private readonly ?string $description,
        #[Property(description: 'Description', type: 'array', items: new Items(ref: KeyLayout::class))]
        private readonly array $keys = [],
        #[Property(description: 'Title of the group', type: 'string', example: 'value', nullable: true)]
        private readonly ?string $title = null,
        #[Property(
            description: 'Sub groups the keys of this group are assigned to, ordered by their first key',
            type: 'array',
            items: new Items(ref: SubGroupLayout::class),
            example: [[
                'identifier' => '01JBQ8X9Z0ABCDEFGHJKMNPQRS',
                'name' => 'dimensions',
                'description' => 'Physical dimensions',
            ]]
        )]
        private readonly array $subGroups = [],
        #[Property(
            description: 'Whether `title` came from a stored label row, which is the only case in'
                . ' which it is already written in the requested language. A title that fell back'
                . ' to the group name reports false',
            type: 'boolean',
            example: true
        )]
        private readonly bool $titleTranslated = false,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * @return KeyLayout[]
     */
    public function getKeys(): array
    {
        return $this->keys;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    /**
     * @return SubGroupLayout[]
     */
    public function getSubGroups(): array
    {
        return $this->subGroups;
    }

    public function isTitleTranslated(): bool
    {
        return $this->titleTranslated;
    }
}
