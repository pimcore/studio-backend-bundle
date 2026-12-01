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

namespace Pimcore\Model\DataObject;

/**
 * Stands in for the generated class of an object that owns a forward relation targeted by a
 * ReverseObjectRelation: it declares the getter/setter pair of its relation field like the
 * generated classes do and records saves instead of touching the database.
 *
 * @internal
 */
class ReverseRelationOwnerTestObject extends Concrete
{
    private mixed $publisher = null;

    private ?string $title = null;

    private int $saveCount = 0;

    private int $relatedReads = 0;

    private ?string $code = null;

    private ?Concrete $nextParentForInheritance = null;

    public function getPublisher(): mixed
    {
        return $this->publisher;
    }

    public function setPublisher(mixed $publisher): static
    {
        $this->publisher = $publisher;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getRelated(): array
    {
        $this->relatedReads++;

        return [];
    }

    public function getRelatedReads(): int
    {
        return $this->relatedReads;
    }

    public function save(array $parameters = []): static
    {
        $this->saveCount++;

        return $this;
    }

    public function getSaveCount(): int
    {
        return $this->saveCount;
    }

    public function setNextParentForInheritance(?Concrete $parent): void
    {
        $this->nextParentForInheritance = $parent;
    }

    public function getNextParentForInheritance(): ?Concrete
    {
        return $this->nextParentForInheritance;
    }
}

/**
 * An owner whose getters may return a value a hook provides instead of the stored one.
 *
 * @internal
 */
class ReverseRelationOwnerWithHookTestObject extends ReverseRelationOwnerTestObject implements PreGetValueHookInterface
{
    public function preGetValue(string $key): mixed
    {
        return null;
    }
}

/**
 * An owner whose title getter derives its value from the relation field, as a custom getter may.
 *
 * @internal
 */
class ReverseRelationOwnerWithDerivedTitleTestObject extends ReverseRelationOwnerTestObject
{
    public function getTitle(): ?string
    {
        return empty($this->getPublisher()) ? null : 'linked';
    }
}
