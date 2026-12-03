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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\GroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabelsParameters;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\EntityLabelReaderInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelEntityResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreEntityLabelService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use function array_map;
use function implode;
use function range;

/**
 * What the grid's one read answers, and what it refuses before a statement is built.
 *
 * @internal
 */
final class StoreEntityLabelServiceTest extends Unit
{
    private const int STORE_ID = 34;

    private const string KEY_TYPE = 'key';

    private const string LANGUAGE_DE = 'de';

    /**
     * @var array<int, array{storeId: int, entityType: LabelEntityType, entityIds: int[]}>
     */
    private array $reads = [];

    protected function _before(): void
    {
        $this->reads = [];
    }

    public function testThePageIsAnsweredAsOneEntryPerEntityInTheOrderTheReadKeyedThem(): void
    {
        $answer = $this->createService([
            11 => [new LabelDetail(self::LANGUAGE_DE, 'Gewicht', 'in kg')],
            12 => [],
        ])->getEntityLabels(self::STORE_ID, self::KEY_TYPE, new StoreEntityLabelsParameters('11,12'));

        $this->assertSame(self::STORE_ID, $answer->getStoreId());
        $this->assertSame(self::KEY_TYPE, $answer->getEntityType());
        $this->assertSame([11, 12], array_map(
            static fn ($item): int => $item->getEntityId(),
            $answer->getItems()
        ));
        $this->assertCount(1, $answer->getItems()[0]->getLabels());
        $this->assertSame([], $answer->getItems()[1]->getLabels());
    }

    public function testTheIdsOfTheQueryStringReachTheReadAsIntegers(): void
    {
        $this->createService([])->getEntityLabels(
            self::STORE_ID,
            self::KEY_TYPE,
            new StoreEntityLabelsParameters(' 11 , 12 ,11, ,x,-3,0')
        );

        $this->assertSame(
            [['storeId' => self::STORE_ID, 'entityType' => LabelEntityType::Key, 'entityIds' => [11, 12]]],
            $this->reads
        );
    }

    public function testAnUnknownEntityTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService([])->getEntityLabels(
            self::STORE_ID,
            'banana',
            new StoreEntityLabelsParameters('1')
        );
    }

    /**
     * The store level has no listing, so a page of it is a question with no answer rather than an
     * empty one.
     */
    public function testTheStoreLevelIsRefusedBecauseItHasNoListing(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService([])->getEntityLabels(
            self::STORE_ID,
            LabelEntityType::Store->value,
            new StoreEntityLabelsParameters('1')
        );
    }

    public function testAStoreThatIsNotThereIsNotFoundRatherThanAnEmptyPage(): void
    {
        $this->expectException(NotFoundException::class);

        $this->createService([], storeExists: false)->getEntityLabels(
            self::STORE_ID,
            self::KEY_TYPE,
            new StoreEntityLabelsParameters('1')
        );
    }

    public function testMoreIdsThanAPageIsRefusedBeforeAnythingIsRead(): void
    {
        $ids = implode(',', range(1, StoreEntityLabelService::MAX_ENTITIES + 1));

        try {
            $this->createService([])->getEntityLabels(
                self::STORE_ID,
                self::KEY_TYPE,
                new StoreEntityLabelsParameters($ids)
            );
            $this->fail('Expected an oversized page to be refused.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->reads);
        }
    }

    /**
     * @param array<int, LabelDetail[]> $labels
     */
    private function createService(array $labels, bool $storeExists = true): StoreEntityLabelService
    {
        return new StoreEntityLabelService(
            $this->createStoreRepository($storeExists),
            $this->createEntityResolver(),
            $this->createReader($labels)
        );
    }

    /**
     * @param array<int, LabelDetail[]> $labels
     */
    private function createReader(array $labels): EntityLabelReaderInterface
    {
        return new class($this->reads, $labels) implements EntityLabelReaderInterface {
            /**
             * @param array<int, array{storeId: int, entityType: LabelEntityType, entityIds: int[]}> $reads
             * @param array<int, LabelDetail[]> $labels
             */
            public function __construct(
                private array &$reads,
                private readonly array $labels,
            ) {
            }

            public function getByEntities(int $storeId, LabelEntityType $entityType, array $entityIds): array
            {
                $this->reads[] = ['storeId' => $storeId, 'entityType' => $entityType, 'entityIds' => $entityIds];

                return $this->labels;
            }
        };
    }

    private function createStoreRepository(bool $exists): StoreRepositoryInterface
    {
        if (!$exists) {
            return $this->makeEmpty(StoreRepositoryInterface::class, [
                'getById' => static function (int $id): StoreConfig {
                    throw new NotFoundException('Store', $id);
                },
            ]);
        }

        return $this->makeEmpty(StoreRepositoryInterface::class, [
            'getById' => static fn (): StoreConfig => new StoreConfig(),
        ]);
    }

    private function createEntityResolver(): LabelEntityResolver
    {
        return new LabelEntityResolver(
            $this->makeEmpty(StoreRepositoryInterface::class),
            $this->makeEmpty(CollectionRepositoryInterface::class),
            $this->makeEmpty(GroupRepositoryInterface::class),
            $this->makeEmpty(SubGroupRepositoryInterface::class),
            $this->makeEmpty(KeyRepositoryInterface::class)
        );
    }
}
