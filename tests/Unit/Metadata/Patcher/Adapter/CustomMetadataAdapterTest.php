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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Patcher\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\Adapter\DateAdapter;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Patcher\Adapter\CustomMetadataAdapter;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Repository\MetadataRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceService;
use Pimcore\Model\Asset;
use Pimcore\Model\UserInterface;

/**
 * Patching an existing date entry of an asset, through the real resolver and date adapter.
 *
 * @internal
 */
final class CustomMetadataAdapterTest extends Unit
{
    private const string NAME = 'release-date';

    private const int STORED = 1700000100;

    private ?array $written = null;

    /**
     * @throws Exception
     */
    public function testATimestampSentAsAStringIsStoredAsTheTimestamp(): void
    {
        $this->patchDate('1700000000');

        $this->assertSame(1700000000.0, $this->writtenDate());
    }

    /**
     * @throws Exception
     */
    public function testAnEmptyStringClearsTheDateLikeNull(): void
    {
        $this->patchDate(null);
        $clearedByNull = $this->writtenDate();

        $this->patchDate('');

        $this->assertNotSame(self::STORED, $this->writtenDate());
        $this->assertSame($clearedByNull, $this->writtenDate());
        $this->assertEmpty($this->writtenDate());
    }

    /**
     * @throws Exception
     */
    public function testAValueThatIsNoTimestampIsRejectedAndNothingIsWritten(): void
    {
        try {
            $this->patchDate('tomorrow');
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertNull($this->written);
    }

    /**
     * @throws Exception
     */
    private function patchDate(mixed $value): void
    {
        $this->written = null;
        $asset = null;
        $asset = $this->makeEmpty(Asset::class, [
            'getMetadata' => [
                ['name' => self::NAME, 'language' => '', 'type' => 'date', 'data' => self::STORED],
            ],
            'setMetadata' => function (array $metadata) use (&$asset) {
                $this->written = $metadata;

                return $asset;
            },
        ]);

        $this->createAdapter()->patch(
            $asset,
            ['metadata' => [['name' => self::NAME, 'language' => '', 'data' => $value]]],
            $this->makeEmpty(UserInterface::class)
        );
    }

    private function writtenDate(): mixed
    {
        $this->assertNotNull($this->written, 'Expected the metadata to be written');
        $this->assertCount(1, $this->written);

        return $this->written[0]['data'];
    }

    /**
     * @throws Exception
     */
    private function createAdapter(): CustomMetadataAdapter
    {
        $dataAdapterService = $this->makeEmpty(DataAdapterServiceInterface::class, [
            'getDenormalizerAdapter' => new DateAdapter(),
        ]);

        return new CustomMetadataAdapter(
            $this->makeEmpty(ColumnConfigurationServiceInterface::class),
            new DataResolverServiceService($dataAdapterService),
            $this->makeEmpty(MetadataRepositoryInterface::class)
        );
    }
}
