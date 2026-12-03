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
use Pimcore\Bundle\CustomReportsBundle\Tool\Config;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Hydrator\ColumnHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Hydrator\CustomReportHydrator;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\AdapterServiceInterface;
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

    private function createHydrator(): CustomReportHydrator
    {
        $columnHydrator = $this->createMock(ColumnHydratorInterface::class);
        $columnHydrator->method('getCustomReportColumnConfiguration')->willReturn([]);

        return new CustomReportHydrator($columnHydrator, $this->createMock(AdapterServiceInterface::class));
    }
}
