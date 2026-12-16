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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Bundle\CustomReport\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\CustomReportsBundle\Tool\Adapter\CustomReportAdapterInterface;
use Pimcore\Bundle\CustomReportsBundle\Tool\Config;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Hydrator\ColumnHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Hydrator\CustomReportHydrator;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Schema\CustomReportUpdate;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\AdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use ReflectionProperty;

/**
 * @internal
 */
final class CustomReportHydratorTest extends Unit
{
    public function testAReportWithoutDatesIsHydrated(): void
    {
        // a report from the symfony config carries no creation or modification date
        $details = $this->createHydrator()->extractReportDetails($this->createConfig(false));

        $this->assertSame('vendor_report', $details->getName());
        $this->assertNull($details->getCreationDate());
        $this->assertNull($details->getModificationDate());
        $this->assertFalse($details->getWriteable());
    }

    public function testTheDatesOfAReportAreKept(): void
    {
        $config = $this->createConfig(true);
        $config->setCreationDate(1567409307);
        $config->setModificationDate(1736762668);

        $details = $this->createHydrator()->extractReportDetails($config);

        $this->assertSame(1567409307, $details->getCreationDate());
        $this->assertSame(1736762668, $details->getModificationDate());
        $this->assertTrue($details->getWriteable());
    }

    public function testTheAdapterIsResolvedFromTheDataSourceOfTheUpdate(): void
    {
        // a report that was just created has no data source yet: the adapter that is asked for must be the one of
        // the data source that is saved, not an assumed default one
        $resolvedTypes = [];
        $adapter = $this->createMock(CustomReportAdapterInterface::class);
        $adapter->method('getPagination')->willReturn(false);
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->method('getAdapter')->willReturnCallback(
            static function (Config $report) use (&$resolvedTypes, $adapter): CustomReportAdapterInterface {
                $resolvedTypes[] = $report->getDataSourceConfig()?->type;

                return $adapter;
            }
        );

        $config = $this->createConfig(true);
        $this->createHydrator($adapterService)->dehydrateReportDetails(
            $config,
            $this->createUpdate([['type' => 'otherAdapter', 'sql' => 'id']])
        );

        $this->assertSame(['otherAdapter'], $resolvedTypes);
        $this->assertFalse($config->getPagination());
        $this->assertSame('otherAdapter', $config->getDataSourceConfig()?->type);
    }

    public function testAnUpdateWithoutDataSourceDoesNotResolveAnAdapter(): void
    {
        // saving a report before a data source was chosen (e.g. only the name was changed) must not assume an adapter
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->expects($this->never())->method('getAdapter');

        $config = $this->createConfig(true);
        $config->setDataSourceConfig([['type' => 'otherAdapter']]);
        $config->setPagination(false);

        $this->createHydrator($adapterService)->dehydrateReportDetails($config, $this->createUpdate([]));

        $this->assertNull($config->getDataSourceConfig());
        $this->assertSame('Report', $config->getNiceName());
        $this->assertFalse($config->getPagination());
    }

    public function testAnUpdateForAnUnavailableAdapterIsRejected(): void
    {
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->method('getAdapter')->willThrowException(new NotFoundException('Adapter', 'gone', 'type'));

        $this->expectException(NotFoundException::class);

        $this->createHydrator($adapterService)->dehydrateReportDetails(
            $this->createConfig(true),
            $this->createUpdate([['type' => 'gone']])
        );
    }

    private function createUpdate(array $dataSourceConfig): CustomReportUpdate
    {
        return new CustomReportUpdate(
            sql: '',
            columnConfigurations: [],
            niceName: 'Report',
            group: '',
            groupIconClass: '',
            iconClass: '',
            menuShortcut: false,
            reportClass: '',
            chartType: '',
            sharedUserNames: [],
            sharedRoleNames: [],
            sharedGlobally: false,
            dataSourceConfig: $dataSourceConfig,
        );
    }

    private function createConfig(bool $isWriteable): Config
    {
        $dao = $this->createMock(Config\Dao::class);
        $dao->method('isWriteable')->willReturn($isWriteable);

        $config = new Config();
        // the location aware daos are no AbstractDao, so setDao() does not take them
        (new ReflectionProperty($config, 'dao'))->setValue($config, $dao);
        $config->setName('vendor_report');

        return $config;
    }

    private function createHydrator(?AdapterServiceInterface $adapterService = null): CustomReportHydrator
    {
        $columnHydrator = $this->createMock(ColumnHydratorInterface::class);
        $columnHydrator->method('getCustomReportColumnConfiguration')->willReturn([]);
        $columnHydrator->method('dehydrateColumnConfiguration')->willReturn([]);

        return new CustomReportHydrator(
            $columnHydrator,
            $adapterService ?? $this->createMock(AdapterServiceInterface::class)
        );
    }
}
