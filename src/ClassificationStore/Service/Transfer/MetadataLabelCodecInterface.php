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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;

/**
 * The two reserved prefixes a label travels under inside a member level's `customMetadata` map,
 * and the only place that decides what a locale segment is.
 *
 * Import routes the reserved pairs out of the map and writes them as label rows; export reads the
 * rows back and writes them in again. Routing out rather than leaving them in is what makes a
 * per-language import compose: `customMetadata` is written wholesale, so a German-only file would
 * replace the map and take the English pairs with it, while a label row is an upsert on
 * (entityType, entityId, language).
 *
 * @internal
 */
interface MetadataLabelCodecInterface
{
    /**
     * The prefix a translated title travels under; the one the metadata workaround already uses.
     */
    public const string TITLE_PREFIX = 'localized_internal_title.';

    /**
     * The prefix a translated description travels under.
     */
    public const string DESCRIPTION_PREFIX = 'localized_internal_description.';

    /**
     * Whether the segment is a locale at all - language, optional script, optional region. Nothing
     * more is asked: a locale the installation has not enabled is still a locale and is kept
     * verbatim, which is shipped, documented behaviour.
     */
    public function isLocale(string $segment): bool;

    /**
     * Refuses a reserved pair whose locale segment is not a locale, or whose value is not a string.
     *
     * @param array<string, mixed>|null $customMetadata
     *
     * @throws InvalidArgumentException
     */
    public function assertReservedPairs(?array $customMetadata, string $section): void;

    /**
     * The map with every reserved pair taken out: what the row's `customMetadata` column is written
     * from. A map of nothing but reserved pairs still writes an empty map rather than null, because
     * the entry did supply one.
     *
     * @param array<string, mixed>|null $customMetadata
     *
     * @return array<string, mixed>|null
     */
    public function stripReservedPairs(?array $customMetadata): ?array;

    /**
     * The reserved pairs as one label text per language, in the order the map carries them.
     *
     * @param array<string, mixed>|null $customMetadata
     *
     * @return list<ArtifactLabelText>
     */
    public function readReservedPairs(?array $customMetadata): array;

    /**
     * The other direction: the row's own metadata with one reserved pair written back per stored
     * label text. A row with no metadata and no label keeps the null the export has always written.
     *
     * @param array<string, mixed>|null $customMetadata
     * @param list<ArtifactLabelText> $labels
     *
     * @return array<string, mixed>|null
     */
    public function writeReservedPairs(?array $customMetadata, array $labels): ?array;
}
