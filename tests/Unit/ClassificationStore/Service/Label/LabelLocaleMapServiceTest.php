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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMap;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapConfirm;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapForget;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelLocaleMapService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInference;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInferenceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use function array_map;
use function str_repeat;

/**
 * The deciding side of the label locale map: the server derives the canonical column, a second
 * confirmation of the same column wins, and forgetting one nothing confirmed is not an error.
 *
 * @internal
 */
final class LabelLocaleMapServiceTest extends Unit
{
    private const int STORE_ID = 1;

    private const string GERMAN = 'de';

    private const string SOURCE_COLUMN = 'DESCRIPTION_DE';

    private const string CANONICAL_COLUMN = 'description_de';

    private InMemoryLabelLocaleMapRepository $repository;

    protected function _before(): void
    {
        $this->repository = new InMemoryLabelLocaleMapRepository();
    }

    /**
     * A client sends the column as the file spells it and never computes the canonical form, so
     * the two cannot disagree on the next import.
     */
    public function testTheServerDerivesTheCanonicalColumnFromTheSpellingTheClientSends(): void
    {
        $this->createService()->confirm(
            self::STORE_ID,
            new LabelLocaleMapConfirm('Description DE', self::GERMAN)
        );

        $this->assertSame([[
            'method' => 'confirm',
            'storeId' => self::STORE_ID,
            'sourceColumn' => 'Description DE',
            'canonicalColumn' => self::CANONICAL_COLUMN,
            'language' => self::GERMAN,
        ]], $this->repository->getCalls());
    }

    /**
     * Dashes, spaces and case are what canonicalisation is for: every spelling of the one column
     * reaches the one confirmation the import looks up.
     */
    public function testADifferentlySpelledHeaderReachesTheSameConfirmation(): void
    {
        $service = $this->createService();

        foreach ([self::SOURCE_COLUMN, 'description-de', 'Description DE'] as $spelling) {
            $map = $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm($spelling, self::GERMAN));
        }

        $this->assertSame([self::CANONICAL_COLUMN], self::canonicalColumnsOf($map));
        $this->assertSame('Description DE', $this->repository->getSourceColumn(
            self::STORE_ID,
            self::CANONICAL_COLUMN
        ));
    }

    /**
     * Confirming twice is a person changing their mind, not a collision.
     */
    public function testASecondConfirmationOfTheSameColumnWinsRatherThanBeingRefused(): void
    {
        $service = $this->createService();

        $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, self::GERMAN));
        $map = $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, 'en'));

        $this->assertSame([self::CANONICAL_COLUMN], self::canonicalColumnsOf($map));
        $this->assertSame('en', $map->getEntries()[0]->getLanguage());
    }

    /**
     * The caller asked for the column not to be bound, and it already is not.
     */
    public function testForgettingAColumnThatWasNeverConfirmedIsNotAnError(): void
    {
        $this->createService()->forget(self::STORE_ID, new LabelLocaleMapForget('Spalte 4'));

        $this->assertSame([], $this->createService()->getMap(self::STORE_ID)->getEntries());
        $this->assertSame('forget', $this->repository->getCalls()[0]['method']);
    }

    public function testAForgetFindsTheConfirmationHoweverTheColumnIsSpelled(): void
    {
        $service = $this->createService();
        $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, self::GERMAN));

        $service->forget(self::STORE_ID, new LabelLocaleMapForget('description-de'));

        $this->assertSame([], $service->getMap(self::STORE_ID)->getEntries());
    }

    /**
     * The map binds the same vocabulary the label table stores, so a locale the installation has
     * not enabled yet is kept and simply not reached until it is.
     */
    public function testALanguageTheInstallationHasNotEnabledIsStoredVerbatim(): void
    {
        $map = $this->createService()->confirm(
            self::STORE_ID,
            new LabelLocaleMapConfirm(self::SOURCE_COLUMN, 'es_MX')
        );

        $this->assertSame('es_MX', $map->getEntries()[0]->getLanguage());
    }

    /**
     * The map carries no foreign key to the store table, so a row for a store that does not exist
     * would be one nothing ever reads.
     */
    public function testAnUnknownStoreIsRefusedBeforeAnythingIsWritten(): void
    {
        $service = $this->createService(exists: false);

        $this->expectException(NotFoundException::class);

        try {
            $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, self::GERMAN));
        } finally {
            $this->assertSame([], $this->repository->getCalls());
        }
    }

    public function testAnUnknownStoreIsRefusedBeforeAColumnIsForgotten(): void
    {
        $service = $this->createService(exists: false);

        $this->expectException(NotFoundException::class);

        try {
            $service->forget(self::STORE_ID, new LabelLocaleMapForget(self::SOURCE_COLUMN));
        } finally {
            $this->assertSame([], $this->repository->getCalls());
        }
    }

    /**
     * Longer than the column holds, which the label table refuses for the same reason: a value the
     * row cannot carry is one no import would find again.
     */
    public function testALanguageLongerThanTheRowHoldsIsRefusedRatherThanWritten(): void
    {
        $service = $this->createService();

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->confirm(
                self::STORE_ID,
                new LabelLocaleMapConfirm(self::SOURCE_COLUMN, str_repeat('a', 17))
            );
        } finally {
            $this->assertSame([], $this->repository->getCalls());
        }
    }

    public function testASourceColumnLongerThanTheRowHoldsIsRefusedRatherThanWritten(): void
    {
        $service = $this->createService();

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->confirm(
                self::STORE_ID,
                new LabelLocaleMapConfirm(str_repeat('a', 256), self::GERMAN)
            );
        } finally {
            $this->assertSame([], $this->repository->getCalls());
        }
    }

    /**
     * A column the binder would skip is one nothing could ever look up, so the service refuses it
     * rather than keeping a row that cannot bind. The shipped inference folds no non-empty column
     * to nothing, so the refusal is asked of an inference that does.
     */
    public function testAColumnThatCanonicalisesToNothingIsRefused(): void
    {
        $service = $this->createService(inference: $this->makeEmpty(
            LabelColumnInferenceInterface::class,
            ['canonicalize' => '']
        ));

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, self::GERMAN));
        } finally {
            $this->assertSame([], $this->repository->getCalls());
        }
    }

    public function testTheMapIsReportedUnderTheCanonicalColumnOrderedStably(): void
    {
        $service = $this->createService();
        $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm('fr-FR', 'fr'));
        $service->confirm(self::STORE_ID, new LabelLocaleMapConfirm(self::SOURCE_COLUMN, self::GERMAN));

        $map = $service->getMap(self::STORE_ID);

        $this->assertSame(self::STORE_ID, $map->getStoreId());
        $this->assertSame([self::CANONICAL_COLUMN, 'fr_fr'], self::canonicalColumnsOf($map));
        $this->assertSame([self::GERMAN, 'fr'], array_map(
            static fn (LabelLocaleMapEntry $entry): string => $entry->getLanguage(),
            $map->getEntries()
        ));
    }

    private function createService(
        bool $exists = true,
        ?LabelColumnInferenceInterface $inference = null,
    ): LabelLocaleMapService {
        return new LabelLocaleMapService(
            $this->createStoreRepository($exists),
            $this->repository,
            $inference ?? new LabelColumnInference()
        );
    }

    private function createStoreRepository(bool $exists): StoreRepositoryInterface
    {
        if (!$exists) {
            return $this->makeEmpty(StoreRepositoryInterface::class, [
                'getById' => static function (int $id): StoreConfig {
                    throw new NotFoundException('store configuration', $id);
                },
            ]);
        }

        return $this->makeEmpty(StoreRepositoryInterface::class, ['getById' => new StoreConfig()]);
    }

    /**
     * @return list<string>
     */
    private static function canonicalColumnsOf(LabelLocaleMap $map): array
    {
        return array_map(
            static fn (LabelLocaleMapEntry $entry): string => $entry->getCanonicalColumn(),
            $map->getEntries()
        );
    }
}
