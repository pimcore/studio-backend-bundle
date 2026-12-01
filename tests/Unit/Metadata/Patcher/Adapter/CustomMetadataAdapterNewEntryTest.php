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
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\Adapter\DateAdapter;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Patcher\Adapter\CustomMetadataAdapter;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Repository\MetadataRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceService;
use Pimcore\Model\Asset;
use Pimcore\Model\Metadata\Predefined;
use Pimcore\Model\UserInterface;

/**
 * Adding a metadata entry the asset does not have yet.
 *
 * @internal
 */
final class CustomMetadataAdapterNewEntryTest extends Unit
{
    private ?array $written = null;

    public static function falsyValues(): array
    {
        return [
            'checkbox false' => ['checkbox', false],
            'numeric 0' => ['numeric', 0],
            'numeric 0.0' => ['numeric', 0.0],
            'input "0"' => ['input', '0'],
        ];
    }

    /**
     * @dataProvider falsyValues
     *
     * @throws Exception
     */
    public function testAFalsyValueIsStoredAsSent(string $type, mixed $value): void
    {
        $this->addEntry($type, ['data' => $value]);

        $this->assertSame($value, $this->writtenData());
    }

    /**
     * @throws Exception
     */
    public function testATruthyValueIsStoredAsSent(): void
    {
        $this->addEntry('input', ['data' => 'title']);

        $this->assertSame('title', $this->writtenData());
    }

    public static function emptyValues(): array
    {
        return [
            'null' => [['data' => null]],
            'empty string' => [['data' => '']],
            'no data' => [[]],
        ];
    }

    /**
     * @dataProvider emptyValues
     *
     * @throws Exception
     */
    public function testAnEmptyValueIsStoredEmpty(array $data): void
    {
        $this->addEntry('input', $data);

        $this->assertSame('', $this->writtenData());
    }

    /**
     * @throws Exception
     */
    public function testADateOfZeroIsStoredAsTheTimestampZero(): void
    {
        $this->addEntry('date', ['data' => 0], $this->dateAdapterService());

        $this->assertSame(0.0, $this->writtenData());
    }

    /**
     * @throws Exception
     */
    public function testADateOfStringZeroIsStoredAsTheTimestampZero(): void
    {
        $this->addEntry('date', ['data' => '0'], $this->dateAdapterService());

        $this->assertSame(0.0, $this->writtenData());
    }

    /**
     * @throws Exception
     */
    public function testAnInvalidFalsyDateIsRejectedWithoutWriting(): void
    {
        try {
            $this->addEntry('date', ['data' => false], $this->dateAdapterService());
        } catch (InvalidArgumentException) {
            $this->assertNull($this->written, 'Expected the metadata not to be written');

            return;
        }

        $this->fail(
            'Expected the date false to be rejected, the metadata was written as ' .
            var_export($this->written, true)
        );
    }

    /**
     * @throws Exception
     */
    private function dateAdapterService(): DataAdapterServiceInterface
    {
        return $this->makeEmpty(DataAdapterServiceInterface::class, [
            'getDenormalizerAdapter' => new DateAdapter(),
        ]);
    }

    /**
     * @throws Exception
     * @throws InvalidArgumentException when the data adapter rejects the value
     */
    private function addEntry(string $type, array $data, ?DataAdapterServiceInterface $dataAdapterService = null): void
    {
        $this->written = null;
        $asset = null;
        $asset = $this->makeEmpty(Asset::class, [
            'getMetadata' => [],
            'setMetadata' => function (array $metadata) use (&$asset) {
                $this->written = $metadata;

                return $asset;
            },
        ]);

        $adapter = new CustomMetadataAdapter(
            $this->makeEmpty(ColumnConfigurationServiceInterface::class),
            new DataResolverServiceService(
                $dataAdapterService ?? $this->makeEmpty(DataAdapterServiceInterface::class)
            ),
            $this->makeEmpty(MetadataRepositoryInterface::class, [
                'getPredefinedMetadataByName' => (new Predefined())->setType($type),
            ])
        );

        $adapter->patch(
            $asset,
            ['metadata' => [['name' => 'flag', 'language' => '', ...$data]]],
            $this->makeEmpty(UserInterface::class)
        );
    }

    private function writtenData(): mixed
    {
        $this->assertNotNull($this->written, 'Expected the metadata to be written');
        $this->assertCount(1, $this->written);

        return $this->written[0]['data'];
    }
}
