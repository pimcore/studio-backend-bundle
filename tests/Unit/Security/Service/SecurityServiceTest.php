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
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Workflow\Manager;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use function in_array;

/**
 * @internal
 */
final class SecurityServiceTest extends Unit
{
    /**
     * @dataProvider elementTypeProvider
     */
    public function testModulePermissionGrantsUserWithThePermission(string $elementClass, string $permission): void
    {
        $this->getService()->hasElementModulePermission(
            $this->makeEmpty($elementClass),
            $this->createUser([$permission])
        );

        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testModulePermissionDeniesUserWithoutThePermission(string $elementClass, string $permission): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage($permission);

        // The user holds the other two module permissions, only the one of the element type is missing
        $others = array_diff(['objects', 'assets', 'documents'], [$permission]);
        $this->getService()->hasElementModulePermission(
            $this->makeEmpty($elementClass),
            $this->createUser($others)
        );
    }

    public function testModulePermissionDeniesUnknownElementType(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->getService()->hasElementModulePermission(
            $this->makeEmpty(ElementInterface::class),
            $this->createUser(['objects', 'assets', 'documents'])
        );
    }

    public static function elementTypeProvider(): array
    {
        return [
            'data object' => [Folder::class, 'objects'],
            'asset' => [Asset::class, 'assets'],
            'document' => [Document::class, 'documents'],
        ];
    }

    private function createUser(array $permissions): UserInterface
    {
        return $this->makeEmpty(UserInterface::class, [
            'isAllowed' => static fn (string $key): bool => in_array($key, $permissions, true),
        ]);
    }

    private function getService(): SecurityService
    {
        return new SecurityService(
            $this->makeEmpty(ElementPermissionServiceInterface::class),
            $this->makeEmpty(AuthenticationResolverInterface::class),
            $this->makeEmpty(TokenStorageInterface::class),
            $this->makeEmpty(Manager::class),
            $this->makeEmpty(PendingSessionCheckerInterface::class, ['isCodePending' => false]),
            new RequestStack(),
        );
    }
}
