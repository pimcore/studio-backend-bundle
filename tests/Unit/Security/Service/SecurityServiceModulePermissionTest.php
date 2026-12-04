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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Security\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Permission\ElementPermissionServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityService;
use Pimcore\Bundle\StudioBackendBundle\Security\TwoFactor\PendingSessionCheckerInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Workflow\Manager;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @internal
 */
final class SecurityServiceModulePermissionTest extends Unit
{
    /**
     * @dataProvider elementProvider
     */
    public function testModulePermissionIsRequiredForTheElementType(string $elementClass, string $permission): void
    {
        $element = $this->createMock($elementClass);

        $denied = $this->createMock(UserInterface::class);
        $denied->method('isAllowed')->willReturnCallback(static fn (string $p): bool => $p !== $permission);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage($permission);
        $this->createService()->hasElementModulePermission($element, $denied);
    }

    /**
     * @dataProvider elementProvider
     */
    public function testModulePermissionPassesWithTheMatchingPermission(string $elementClass, string $permission): void
    {
        $element = $this->createMock($elementClass);

        $user = $this->createMock(UserInterface::class);
        $user->expects($this->once())->method('isAllowed')->with($permission)->willReturn(true);

        $this->createService()->hasElementModulePermission($element, $user);
    }

    public function testElementOfAnUnknownTypeIsDenied(): void
    {
        $user = $this->createMock(UserInterface::class);
        $user->expects($this->never())->method('isAllowed');

        $this->expectException(ForbiddenException::class);
        $this->createService()->hasElementModulePermission($this->createMock(ElementInterface::class), $user);
    }

    public static function elementProvider(): array
    {
        return [
            'data object' => [Concrete::class, 'objects'],
            'asset' => [Asset::class, 'assets'],
            'document' => [Document::class, 'documents'],
        ];
    }

    private function createService(): SecurityService
    {
        return new SecurityService(
            $this->createMock(ElementPermissionServiceInterface::class),
            $this->createMock(AuthenticationResolverInterface::class),
            $this->createMock(TokenStorageInterface::class),
            $this->createMock(Manager::class),
            $this->createMock(PendingSessionCheckerInterface::class),
            new RequestStack(),
        );
    }
}
