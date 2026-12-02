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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnCandidate;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInference;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnReading;
use function array_map;

/**
 * Inference proposes and decides nothing. What is asserted here is which readings a column has, and
 * that a reading the column does not have is not invented.
 *
 * @internal
 */
final class LabelColumnInferenceTest extends Unit
{
    private const string GERMAN = 'de';

    private const string GERMAN_GERMANY = 'de_DE';

    private const string BELARUSIAN = 'be';

    private const string DUTCH_BELGIUM = 'nl_BE';

    private const string ENGLISH = 'en';

    /**
     * No ICU locale carries a dash, so the dash is normalised rather than split on: the column is
     * matched whole against the configured languages before anything is taken off it.
     */
    public function testADashedHeaderIsNormalisedToTheConfiguredLanguageRatherThanSplit(): void
    {
        $candidates = $this->infer()->propose('de-DE', [self::ENGLISH, self::GERMAN_GERMANY]);

        $this->assertSame([self::GERMAN_GERMANY], $this->languagesOf($candidates));
        $this->assertSame(LabelColumnReading::LANGUAGE, $candidates[0]->getReading());
    }

    /**
     * The same column against an installation that configures the bare language: the whole column
     * matches nothing, so the last segment is tried - and that is a language, not a region.
     */
    public function testADashedHeaderFallsBackToItsLastSegment(): void
    {
        $candidates = $this->infer()->propose('de-DE', [self::ENGLISH, self::GERMAN]);

        $this->assertSame([self::GERMAN], $this->languagesOf($candidates));
        $this->assertSame(LabelColumnReading::LANGUAGE, $candidates[0]->getReading());
    }

    public function testASuffixedSourceHeaderProposesTheLanguageOfItsLastSegment(): void
    {
        $candidates = $this->infer()->propose('DESCRIPTION_DE', [self::ENGLISH, self::GERMAN]);

        $this->assertSame([self::GERMAN], $this->languagesOf($candidates));
    }

    /**
     * 81 of the 248 region codes parse as languages as well, so a two letter header has both
     * readings and the region one never wins on its own.
     *
     * @dataProvider ambiguousHeaders
     *
     * @param string[] $expected
     */
    public function testATwoLetterHeaderIsOfferedUnderEveryReadingItHas(string $column, array $expected): void
    {
        $candidates = $this->infer()->propose(
            $column,
            [self::ENGLISH, self::BELARUSIAN, self::DUTCH_BELGIUM, 'se', 'sv_SE', 'si', 'sl_SI']
        );

        $this->assertSame($expected, $this->languagesOf($candidates));
        $this->assertSame(LabelColumnReading::LANGUAGE, $candidates[0]->getReading());
        $this->assertSame(LabelColumnReading::REGION, $candidates[1]->getReading());
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public function ambiguousHeaders(): iterable
    {
        yield 'Belarusian or Belgium' => ['BE', [self::BELARUSIAN, self::DUTCH_BELGIUM]];
        yield 'Northern Sami or Sweden' => ['SE', ['se', 'sv_SE']];
        yield 'Sinhala or Slovenia' => ['SI', ['si', 'sl_SI']];
    }

    public function testAColumnNamedAfterALanguageIsProposedUnderThatName(): void
    {
        $inference = $this->infer();
        $languages = [self::ENGLISH, self::GERMAN];

        $this->assertSame([self::GERMAN], $this->languagesOf($inference->propose('German', $languages)));
        $this->assertSame([self::GERMAN], $this->languagesOf($inference->propose('Deutsch', $languages)));
    }

    public function testAColumnNothingConfiguredAnswersForProposesNothing(): void
    {
        $inference = $this->infer();
        $languages = [self::ENGLISH, self::GERMAN];

        $this->assertSame([], $inference->propose('Spalte 4', $languages));
        $this->assertSame([], $inference->propose('0', $languages));
        $this->assertSame([], $inference->propose('   ', $languages));
    }

    /**
     * One column of one store however the source spells it, so that a map confirmed once is found
     * again by the next import of the same source.
     */
    public function testTheCanonicalFormFoldsSpellingButNotContent(): void
    {
        $inference = $this->infer();

        $this->assertSame('de_de', $inference->canonicalize('de-DE'));
        $this->assertSame('de_de', $inference->canonicalize('DE_de'));
        $this->assertSame('de_de', $inference->canonicalize('  de-de  '));
        $this->assertSame('description_de', $inference->canonicalize('DESCRIPTION DE'));
        $this->assertNotSame($inference->canonicalize('de'), $inference->canonicalize('de-DE'));
    }

    private function infer(): LabelColumnInference
    {
        return new LabelColumnInference();
    }

    /**
     * @param list<LabelColumnCandidate> $candidates
     *
     * @return string[]
     */
    private function languagesOf(array $candidates): array
    {
        return array_map(
            static fn (LabelColumnCandidate $candidate): string => $candidate->getLanguage(),
            $candidates
        );
    }
}
