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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\Document\Page;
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

    public function testDeniedViewOnNewSourceThrowsAndKeepsSource(): void
    {
        $hardlink = $this->createHardlink();
        $source = new Page();
        $source->setId(20);

        $resolver = $this->createMock(DocumentResolverInterface::class);
        $resolver->method('getById')->willReturn($source);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use ($source): bool {
                if ($element === $source && $permission === ElementPermissions::VIEW_PERMISSION) {
                    throw new ForbiddenException('denied');
                }

                return true;
            }
        );

        $adapter = new HardlinkAdapter($resolver, $security);

        try {
            $adapter->setData($hardlink, [
                'settingsData' => ['sourceId' => 20],
            ], $this->createMock(UserInterface::class));
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame(10, $hardlink->getSourceId());
        }
    }
}
