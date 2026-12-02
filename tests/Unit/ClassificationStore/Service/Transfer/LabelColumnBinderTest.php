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
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinder;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinding;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInference;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use function array_map;

/**
 * The store's confirmed map is the only thing that binds a column. Everything else is reported.
 *
 * @internal
 */
final class LabelColumnBinderTest extends Unit
{
    private const int STORE_ID = 7;

    private const string GERMAN = 'de';

    private const string GERMAN_GERMANY = 'de_DE';

    private const string ENGLISH = 'en';

    private const string BELARUSIAN = 'be';

    private const string DUTCH_BELGIUM = 'nl_BE';

    private const string DASHED_COLUMN = 'de-DE';

    private const string SUFFIXED_COLUMN = 'DESCRIPTION_DE';

    private const string FOREIGN_COLUMN = 'Spalte 4';

    private const string BLANK_COLUMN = '   ';

    public function testAConfirmedColumnIsBoundToTheLanguageTheMapNames(): void
    {
        $binder = $this->createBinder(['description_de' => self::GERMAN]);

        $binding = $this->bindOne($binder, self::SUFFIXED_COLUMN);

        $this->assertSame(ApplyOutcome::LABEL_BOUND, $binding->getOutcome());
        $this->assertSame(self::GERMAN, $binding->getLanguage());
        $this->assertSame('label column "DESCRIPTION_DE" -> language "de"', $binding->describe());
    }

    /**
     * The map is held under the canonical column, so the next export of the same source binds even
     * where it spells the column with a dash instead of an underscore.
     */
    public function testAConfirmedColumnIsFoundHoweverTheSourceSpellsIt(): void
    {
        $binder = $this->createBinder([$this->infer()->canonicalize(self::GERMAN_GERMANY) => self::GERMAN_GERMANY]);

        $bindings = $binder->bind(self::STORE_ID, [self::DASHED_COLUMN]);

        $this->assertSame(self::GERMAN_GERMANY, $bindings->languageOf(self::DASHED_COLUMN));
        $this->assertSame(self::GERMAN_GERMANY, $bindings->languageOf('DE_de'));
    }

    /**
     * A column inference can read is still not a column anything decided, so it binds nothing and
     * is named with every reading a person would be choosing between.
     */
    public function testAnAmbiguousTwoLetterColumnIsReportedRatherThanTakenAsARegion(): void
    {
        $binder = $this->createBinder([], [self::ENGLISH, self::BELARUSIAN, self::DUTCH_BELGIUM]);

        $binding = $this->bindOne($binder, 'BE');

        $this->assertSame(ApplyOutcome::LABEL_AMBIGUOUS, $binding->getOutcome());
        $this->assertNull($binding->getLanguage());
        $this->assertSame(
            [self::BELARUSIAN, self::DUTCH_BELGIUM],
            array_map(
                static fn ($candidate): string => $candidate->getLanguage(),
                $binding->getCandidates()
            )
        );
        $this->assertSame(
            'label column "BE": proposes language "be" (language subtag), language "nl_BE" (region code);'
            . ' none is confirmed, so the column is skipped',
            $binding->describe()
        );
    }

    /**
     * A single reading is a proposal too: the system cannot tell a column that means a language
     * from one that merely looks like it, which is what a person confirms.
     */
    public function testAnUnconfirmedColumnWithOneReadingStillBindsNothing(): void
    {
        $binding = $this->bindOne($this->createBinder(), self::SUFFIXED_COLUMN);

        $this->assertSame(ApplyOutcome::LABEL_AMBIGUOUS, $binding->getOutcome());
        $this->assertNull($binding->getLanguage());
    }

    public function testAColumnNothingReadsIsReportedUnmappedAndNotGuessed(): void
    {
        $binder = $this->createBinder();

        $bindings = $binder->bind(self::STORE_ID, [self::FOREIGN_COLUMN]);
        $binding = $bindings->all()[0];

        $this->assertSame(ApplyOutcome::LABEL_UNMAPPED, $binding->getOutcome());
        $this->assertSame([], $binding->getCandidates());
        $this->assertNull($bindings->languageOf(self::FOREIGN_COLUMN));
        $this->assertSame(
            'label column "Spalte 4": no system language is confirmed for it, and none is proposed',
            $binding->describe()
        );
    }

    /**
     * The second import of the same source asks the stored map and binds without anything being
     * confirmed again: that is what makes a map worth keeping.
     */
    public function testASecondImportOfTheSameSourceReusesTheStoredMap(): void
    {
        $repository = new class() implements LabelLocaleMapRepositoryInterface {
            public int $writes = 0;

            /**
             * @var array<string, string>
             */
            private array $map = [];

            public function getMap(int $storeId): array
            {
                return $this->map;
            }

            public function confirm(
                int $storeId,
                string $sourceColumn,
                string $canonicalColumn,
                string $language,
            ): void {
                $this->writes++;
                $this->map[$canonicalColumn] = $language;
            }

            public function forget(int $storeId, string $canonicalColumn): void
            {
                unset($this->map[$canonicalColumn]);
            }
        };
        $binder = new LabelColumnBinder($this->infer(), $repository, $this->createToolResolver());

        $columns = [self::SUFFIXED_COLUMN, self::FOREIGN_COLUMN];
        $first = $binder->bind(self::STORE_ID, $columns);

        $this->assertNull($first->languageOf(self::SUFFIXED_COLUMN));

        $repository->confirm(self::STORE_ID, self::SUFFIXED_COLUMN, 'description_de', self::GERMAN);
        $second = $binder->bind(self::STORE_ID, $columns);
        $third = $binder->bind(self::STORE_ID, $columns);

        $this->assertSame(self::GERMAN, $second->languageOf(self::SUFFIXED_COLUMN));
        $this->assertSame(self::GERMAN, $third->languageOf(self::SUFFIXED_COLUMN));
        $this->assertNull($third->languageOf(self::FOREIGN_COLUMN));
        $this->assertSame(1, $repository->writes);
    }

    /**
     * An apply that would create the store has no map to ask, and infers nothing into one.
     */
    public function testAnApplyWithoutAStoreBindsNothing(): void
    {
        $binder = $this->createBinder(['description_de' => self::GERMAN]);
        $binding = $this->bindOne($binder, self::SUFFIXED_COLUMN, null);

        $this->assertSame(ApplyOutcome::LABEL_AMBIGUOUS, $binding->getOutcome());
        $this->assertNull($binding->getLanguage());
    }

    /**
     * A column of nothing but whitespace canonicalises away, so nothing can confirm it. It is
     * decided like any other and reported unmapped; what it must not do is drop out of the report,
     * which is where a reader finds out its labels were skipped.
     */
    public function testAColumnThatCanonicalisesAwayIsStillReported(): void
    {
        $bindings = $this->createBinder()->bind(self::STORE_ID, [self::BLANK_COLUMN]);
        $binding = $bindings->all()[0];

        $this->assertSame(ApplyOutcome::LABEL_UNMAPPED, $binding->getOutcome());
        $this->assertNull($bindings->languageOf(self::BLANK_COLUMN));
        $this->assertSame(
            'label column "   ": no system language is confirmed for it, and none is proposed',
            $binding->describe()
        );
    }

    public function testTheSameColumnSpelledTwoWaysIsOneDecision(): void
    {
        $bindings = $this->createBinder()->bind(self::STORE_ID, [self::DASHED_COLUMN, 'DE_de']);

        $this->assertCount(1, $bindings->all());
    }

    /**
     * @param array<string, string> $map
     * @param string[] $languages
     */
    private function createBinder(array $map = [], array $languages = [self::ENGLISH, self::GERMAN]): LabelColumnBinder
    {
        return new LabelColumnBinder(
            $this->infer(),
            $this->makeEmpty(LabelLocaleMapRepositoryInterface::class, ['getMap' => $map]),
            $this->createToolResolver($languages)
        );
    }

    /**
     * @param string[] $languages
     */
    private function createToolResolver(array $languages = [self::ENGLISH, self::GERMAN]): ToolResolverInterface
    {
        return $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => $languages]);
    }

    private function bindOne(
        LabelColumnBinder $binder,
        string $column,
        ?int $storeId = self::STORE_ID,
    ): LabelColumnBinding {
        return $binder->bind($storeId, [$column])->all()[0];
    }

    private function infer(): LabelColumnInference
    {
        return new LabelColumnInference();
    }
}
