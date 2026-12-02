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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Version\Repository;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Version\VersionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepository;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use ReflectionClass;

/**
 * @internal
 */
final class VersionRepositoryTest extends Unit
{
    public function testElementFromVersionChecksModuleAndWorkspacePermission(): void
    {
        $user = $this->createMock(UserInterface::class);
        $element = $this->createMock(Concrete::class);
        $version = $this->createVersion($element);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())->method('hasElementModulePermission')->with($element, $user);
        $securityService->expects($this->once())
            ->method('hasElementPermission')
            ->with($element, $user, ElementPermissions::VERSIONS_PERMISSION);

        $repository = new VersionRepository($securityService, $this->createMock(VersionResolverInterface::class));

        $this->assertSame($element, $repository->getElementFromVersion($version, $user));
    }

    public function testElementFromVersionIsDeniedWithoutTheModulePermission(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion($this->createMock(Concrete::class));

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('hasElementModulePermission')
            ->willThrowException(new ForbiddenException('User does not have permission: objects'));
        $securityService->expects($this->never())->method('hasElementPermission');

        $repository = new VersionRepository($securityService, $this->createMock(VersionResolverInterface::class));

        $this->expectException(ForbiddenException::class);
        $repository->getElementFromVersion($version, $user);
    }

    /**
     * Version is final and its constructor needs the kernel: build it without the constructor.
     */
    private function createVersion(Concrete $element): Version
    {
        /** @var Version $version */
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();

        return $version->setData($element);
    }
}
