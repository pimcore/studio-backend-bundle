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

use Generator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;

/**
 * Where the entries of an artifact live while it is applied, so that the artifact is never held in
 * PHP whole: the entries, the index of them by name and the ledger of which of them a row has
 * claimed are all behind this interface, and what comes back is a bounded chunk at a time.
 *
 * The instance the container holds is never written to. It is the kind of spill this installation
 * uses, and {@see self::open()} hands out the one an artifact is read into - a document owns that
 * one and closes it when its apply is over.
 *
 * Entries are addressed by section and entry key, the key being what matches an entry to a row: the
 * identifier for an entity, the identifier pair for a relation.
 *
 * @internal
 */
interface ArtifactEntryStoreInterface
{
    /**
     * A new, empty spill of the same kind, ready to be written to. Closing it is the caller's.
     *
     * @throws DatabaseException
     */
    public function open(): self;

    /**
     * Whether the entry was taken: false where the section already holds an entry under the key,
     * which is the file naming one entry twice. `$name` is what the entry is found by on a name
     * lookup, and null for an entry that has none. A spill that writes in chunks may only know of a
     * repeat of an entry it has already written when the chunk is written, at a later add or at
     * {@see self::flush()}; a caller that is refused either way refuses the file.
     *
     * @throws DatabaseException
     *
     * @param array<string, mixed> $entry
     */
    public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool;

    /**
     * Writes what {@see self::add()} has buffered, and answers false where the file named one entry
     * twice and a spill that writes in chunks only found out now. A spill that answers every add at
     * once answers true.
     *
     * @throws DatabaseException
     */
    public function flush(): bool;

    /**
     * Drops every entry the section holds, buffered or written, so that the section can be written
     * again: the file carrying a section twice is read the way decoding it whole reads it, the later
     * copy replacing the earlier one.
     *
     * @throws DatabaseException
     */
    public function clearSection(ArtifactSection $section): void;

    /**
     * The entries the section holds under these keys, by key. A key the section does not hold has
     * no member in the answer.
     *
     * @param list<string> $entryKeys
     *
     * @return array<string, ArtifactStoredEntry>
     */
    public function findByKeys(ArtifactSection $section, array $entryKeys): array;

    /**
     * The entry each name finds, by the name as given. Names are compared the way the name columns
     * of the rows they are matched to are - without regard to case - and where the section holds
     * several entries of one name the first of them in the file's order answers.
     *
     * @param list<string> $names
     *
     * @return array<string, ArtifactStoredEntry>
     */
    public function findByNames(ArtifactSection $section, array $names): array;

    /**
     * Records which row has claimed which entry.
     *
     * @param array<string, int> $claims entry key => the row's id
     */
    public function claim(ArtifactSection $section, array $claims): void;

    /**
     * Notes what the apply has decided about the file's entries and the target's rows, under keys the
     * caller composes: the apply's ledger lives in the spill beside the entries, so that what it
     * knows does not grow in PHP with the artifact. A key written again takes the new value.
     *
     * @throws DatabaseException
     *
     * @param array<string, string> $values
     */
    public function remember(array $values): void;

    /**
     * What {@see self::remember()} noted under these keys. A key never noted has no member in the answer.
     *
     * @throws DatabaseException
     *
     * @param list<string> $keys
     *
     * @return array<string, string>
     */
    public function recall(array $keys): array;

    /**
     * Every entry of the section, in the order the file declares them, by entry key.
     *
     * @return Generator<string, array<string, mixed>>
     */
    public function entries(ArtifactSection $section): Generator;

    /**
     * The entries of the section no row has claimed, in the order the file declares them, by entry
     * key.
     *
     * @return Generator<string, array<string, mixed>>
     */
    public function unclaimed(ArtifactSection $section): Generator;

    /**
     * Gives the spill back. Closing it twice is closing it once.
     */
    public function close(): void;
}
