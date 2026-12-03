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
use function array_keys;
use function is_string;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @internal
 */
final readonly class MetadataLabelCodec implements MetadataLabelCodecInterface
{
    /**
     * A locale and nothing else: a language subtag, an optional script, an optional region. It is
     * deliberately narrower than the label column's 16 characters, because the point of claiming
     * only these two prefixes is that a free-form key such as `title.de` keeps meaning what its
     * author meant - and a segment that reads as a column name rather than a locale, `DESCRIPTION_DE`
     * being the one the retired locale map existed for, is a converter's mistake, not a language.
     */
    private const string LOCALE_PATTERN = '/^[A-Za-z]{2,3}(?:[-_][A-Za-z]{4})?(?:[-_](?:[A-Za-z]{2}|[0-9]{3}))?$/';

    /**
     * The two prefixes this codec claims; every other key of the map is somebody else's.
     */
    private const array PREFIXES = [self::TITLE_PREFIX, self::DESCRIPTION_PREFIX];

    /**
     * {@inheritdoc}
     */
    public function isLocale(string $segment): bool
    {
        return preg_match(self::LOCALE_PATTERN, $segment) === 1;
    }

    /**
     * {@inheritdoc}
     */
    public function assertReservedPairs(?array $customMetadata, string $section): void
    {
        foreach ($customMetadata ?? [] as $key => $value) {
            $locale = $this->localeSegmentOf((string) $key);

            if ($locale === null) {
                continue;
            }

            if (!$this->isLocale($locale)) {
                throw new InvalidArgumentException(sprintf(
                    'The "%s" section carries the reserved label key "%s", whose "%s" is not a locale. '
                    . 'A label travels under a locale such as "de" or "de-DE"; rename the key in the file.',
                    $section,
                    (string) $key,
                    $locale
                ));
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException(sprintf(
                    'The "%s" section needs a string under the reserved label key "%s".',
                    $section,
                    (string) $key
                ));
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function stripReservedPairs(?array $customMetadata): ?array
    {
        if ($customMetadata === null) {
            return null;
        }

        $stripped = [];
        foreach ($customMetadata as $key => $value) {
            if ($this->localeSegmentOf((string) $key) === null) {
                $stripped[$key] = $value;
            }
        }

        return $stripped;
    }

    /**
     * {@inheritdoc}
     */
    public function readReservedPairs(?array $customMetadata): array
    {
        $titles = [];
        $descriptions = [];
        $languages = [];

        foreach ($customMetadata ?? [] as $key => $value) {
            $locale = $this->localeSegmentOf((string) $key);

            if ($locale === null || !is_string($value)) {
                continue;
            }

            $languages[$locale] = true;

            if (str_starts_with((string) $key, self::TITLE_PREFIX)) {
                $titles[$locale] = $value;

                continue;
            }

            $descriptions[$locale] = $value;
        }

        $texts = [];
        foreach (array_keys($languages) as $language) {
            $language = (string) $language;
            $texts[] = new ArtifactLabelText(
                $language,
                $titles[$language] ?? null,
                $descriptions[$language] ?? null
            );
        }

        return $texts;
    }

    /**
     * {@inheritdoc}
     */
    public function writeReservedPairs(?array $customMetadata, array $labels): ?array
    {
        if ($customMetadata === null && $labels === []) {
            return null;
        }

        $written = $this->stripReservedPairs($customMetadata) ?? [];

        foreach ($labels as $label) {
            if ($label->getTitle() !== null) {
                $written[self::TITLE_PREFIX . $label->getLanguage()] = $label->getTitle();
            }

            if ($label->getDescription() !== null) {
                $written[self::DESCRIPTION_PREFIX . $label->getLanguage()] = $label->getDescription();
            }
        }

        return $written;
    }

    /**
     * The locale segment of a reserved key, and null for every key that is not one - a bare
     * `title.de` among them, which is free-form metadata somebody else's converter writes.
     */
    private function localeSegmentOf(string $key): ?string
    {
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return substr($key, strlen($prefix));
            }
        }

        return null;
    }
}
