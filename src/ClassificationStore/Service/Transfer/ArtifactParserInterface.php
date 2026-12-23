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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;

/**
 * @internal
 */
interface ArtifactParserInterface
{
    /**
     * What joins the two endpoints of a relation into the one key its section is held by. A byte no
     * identifier may carry, so that two identifiers can never be read as one pair.
     */
    public const string ENTRY_KEY_SEPARATOR = "\0";

    /**
     * Reads the artifact file and refuses, as one unprocessable payload, anything that is not
     * parseable JSON or does not carry the shape an export writes - a wrongly shaped entry anywhere
     * in it included, because every entry is checked as it is read.
     *
     * The file is read incrementally and its entries are spilled ({@see ArtifactEntryStoreInterface})
     * as they are read, so the document holds no entry in PHP. The spill belongs to the document,
     * which closes it ({@see ArtifactDocument::close()}); a file that is refused leaves none behind.
     *
     * @throws DatabaseException
     * @throws InvalidArgumentException
     */
    public function parse(string $path): ArtifactDocument;

    /**
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    public function readKeyEntry(array $entry): ArtifactKeyEntry;

    /**
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    public function readAssignmentEntry(array $entry): ArtifactAssignmentEntry;

    /**
     * The entry's free metadata with the reserved label pairs taken out: what the row's own
     * `customMetadata` column is written from, so that a per-language import cannot replace the
     * map and lose the languages it says nothing about.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException
     */
    public function readCustomMetadata(array $entry, ArtifactSection $section): ?array;

    /**
     * The other half of the same map: one label text per language the reserved pairs name, in the
     * order the map carries them. An entry that carries none reads as none.
     *
     * @param array<string, mixed> $entry
     *
     * @return list<ArtifactLabelText>
     *
     * @throws InvalidArgumentException
     */
    public function readMetadataLabels(array $entry, ArtifactSection $section): array;

    /**
     * The translated labels of a key entry's options, keyed by option value and then by language.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, array<string, string>>
     *
     * @throws InvalidArgumentException
     */
    public function readOptionLabels(array $entry): array;

    /**
     * The sorter of a relation entry, zero when the entry leaves it out.
     *
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    public function readSorter(array $entry, ArtifactSection $section): int;
}
