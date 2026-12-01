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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Data\Adapter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\HardlinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\UserInterface;

final class HardlinkAdapterSettingsTest extends Unit
{
    private function createAdapter(): HardlinkAdapter
    {
        return new HardlinkAdapter(
            $this->createMock(DocumentResolverInterface::class),
            $this->createMock(SecurityServiceInterface::class)
        );
    }

    private function createHardlink(): Hardlink
    {
        $hardlink = new Hardlink();
        $hardlink->setSourceId(10);

        return $hardlink;
    }

    public function testPartialUpdateKeepsExistingSource(): void
    {
        $hardlink = $this->createHardlink();

        $this->createAdapter()->setData($hardlink, [
            'settingsData' => ['childrenFromSource' => true],
        ], $this->createMock(UserInterface::class));

        $this->assertSame(10, $hardlink->getSourceId());
        $this->assertTrue($hardlink->getChildrenFromSource());
    }

    public function testExplicitNullSourceIdClearsSource(): void
    {
        $hardlink = $this->createHardlink();

        $this->createAdapter()->setData($hardlink, [
            'settingsData' => ['sourceId' => null],
        ], $this->createMock(UserInterface::class));

        $this->assertNull($hardlink->getSourceId());
    }

    public function testExplicitNullSourcePathClearsSource(): void
    {
        $hardlink = $this->createHardlink();

        $this->createAdapter()->setData($hardlink, [
            'settingsData' => ['sourcePath' => null],
        ], $this->createMock(UserInterface::class));

        $this->assertNull($hardlink->getSourceId());
    }
}
