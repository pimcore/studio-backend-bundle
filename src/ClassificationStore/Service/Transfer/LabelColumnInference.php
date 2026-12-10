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

use Locale;
use function class_exists;
use function explode;
use function in_array;
use function mb_strtolower;
use function preg_replace;
use function str_contains;
use function strrpos;
use function substr;
use function trim;

/**
 * Proposes readings of a source column and decides none of them.
 *
 * @internal
 */
// PARKED: unused since labels travel as reserved metadata pairs; the only code that knows 81 of
// 248 region codes also parse as languages, which a human-authored spreadsheet importer would need.
final readonly class LabelColumnInference implements LabelColumnInferenceInterface
{
    private const string SEPARATOR = '_';

    private const string DISPLAY_NAME_LOCALE = 'en';

    /**
     * {@inheritdoc}
     */
    public function canonicalize(string $sourceColumn): string
    {
        $normalized = preg_replace('/[\s-]+/u', self::SEPARATOR, trim($sourceColumn)) ?? '';

        return mb_strtolower($normalized);
    }

    /**
     * {@inheritdoc}
     */
    public function propose(string $sourceColumn, array $configuredLanguages): array
    {
        $canonical = $this->canonicalize($sourceColumn);

        if ($canonical === '') {
            return [];
        }

        $byLanguage = $this->indexByLanguage($configuredLanguages);
        $byRegion = $this->indexByRegion($configuredLanguages);
        $candidates = [];

        foreach ($this->tokensOf($canonical) as $token) {
            $this->addCandidate($candidates, $byLanguage[$token] ?? null, LabelColumnReading::LANGUAGE);

            foreach ($byRegion[$token] ?? [] as $language) {
                $this->addCandidate($candidates, $language, LabelColumnReading::REGION);
            }
        }

        foreach ($this->matchDisplayNames($canonical, $configuredLanguages) as $language) {
            $this->addCandidate($candidates, $language, LabelColumnReading::DISPLAY_NAME);
        }

        return $candidates;
    }

    /**
     * The whole column first, then its last segment: no ICU locale carries a dash, so nothing is
     * split off before the normalised whole has been tried.
     *
     * @return list<string>
     */
    private function tokensOf(string $canonical): array
    {
        $tokens = [$canonical];
        $separator = strrpos($canonical, self::SEPARATOR);

        if ($separator !== false) {
            $tail = substr($canonical, $separator + 1);

            if ($tail !== '' && $tail !== $canonical) {
                $tokens[] = $tail;
            }
        }

        return $tokens;
    }

    /**
     * @param string[] $configuredLanguages
     *
     * @return array<string, string>
     */
    private function indexByLanguage(array $configuredLanguages): array
    {
        $index = [];
        foreach ($configuredLanguages as $language) {
            $index[$this->canonicalize($language)] = $language;
        }

        return $index;
    }

    /**
     * The configured languages that carry a region, by that region.
     *
     * @param string[] $configuredLanguages
     *
     * @return array<string, list<string>>
     */
    private function indexByRegion(array $configuredLanguages): array
    {
        $index = [];
        foreach ($configuredLanguages as $language) {
            $canonical = $this->canonicalize($language);

            if (!str_contains($canonical, self::SEPARATOR)) {
                continue;
            }

            $parts = explode(self::SEPARATOR, $canonical);
            $index[$parts[1]][] = $language;
        }

        return $index;
    }

    /**
     * Configured languages whose name, in English or in itself, is what the column is called.
     *
     * @param string[] $configuredLanguages
     *
     * @return list<string>
     */
    private function matchDisplayNames(string $canonical, array $configuredLanguages): array
    {
        if (!class_exists(Locale::class)) {
            return [];
        }

        $matched = [];
        foreach ($configuredLanguages as $language) {
            $names = [
                $this->canonicalize(Locale::getDisplayLanguage($language, self::DISPLAY_NAME_LOCALE)),
                $this->canonicalize(Locale::getDisplayLanguage($language, $language)),
            ];

            if (in_array($canonical, $names, true)) {
                $matched[] = $language;
            }
        }

        return $matched;
    }

    /**
     * One proposal per language, under the reading that reached it first.
     *
     * @param list<LabelColumnCandidate> $candidates
     */
    private function addCandidate(array &$candidates, ?string $language, LabelColumnReading $reading): void
    {
        if ($language === null) {
            return;
        }

        foreach ($candidates as $candidate) {
            if ($candidate->getLanguage() === $language) {
                return;
            }
        }

        $candidates[] = new LabelColumnCandidate($language, $reading);
    }
}
