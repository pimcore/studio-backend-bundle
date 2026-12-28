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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

/**
 * A parsed store configuration artifact: the store's own three columns, and the entries of every
 * other section behind the spill they were read into, each held by what matches an entry to a row -
 * the identifier for an entity, the identifier pair for a relation.
 *
 * @internal
 */
final readonly class ArtifactDocument
{
    public function __construct(
        private string $storeIdentifier,
        private string $storeName,
        private ?string $storeDescription,
        private ArtifactEntryStoreInterface $entries,
    ) {
    }

    public function getStoreIdentifier(): string
    {
        return $this->storeIdentifier;
    }

    public function getStoreName(): string
    {
        return $this->storeName;
    }

    public function getStoreDescription(): ?string
    {
        return $this->storeDescription;
    }

    public function getEntryStore(): ArtifactEntryStoreInterface
    {
        return $this->entries;
    }

    /**
     * Gives the spill the entries live in back. A document is not read after this.
     */
    public function close(): void
    {
        $this->entries->close();
    }
}
