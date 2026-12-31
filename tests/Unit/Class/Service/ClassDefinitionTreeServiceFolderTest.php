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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\Folder\ClassDefinitionFolderItemHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\Tree\FolderNodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\Tree\NodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\Folder\ClassDefinitionFolderItem;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ClassDefinitionTreeService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

/**
 * The classes used below a folder are listed only for a folder the user may list or view, as the data object
 * tree does. The root is the entry of the class picker and is not checked.
 *
 * @internal
 */
final class ClassDefinitionTreeServiceFolderTest extends Unit
{
    private const int FOLDER_ID = 1166;

    private const int ROOT_ID = 1;

    public function testAFolderTheUserMayNeitherListNorViewIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->createService($this->createFolder([]))->getChildrenClassDefinitionIds(self::FOLDER_ID);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedPermissionProvider(): iterable
    {
        yield 'list only' => ['list'];
        yield 'view only' => ['view'];
    }

    /**
     * @dataProvider allowedPermissionProvider
     */
    public function testAFolderTheUserMayListOrViewIsServed(string $permission): void
    {
        $items = $this->createService($this->createFolder([$permission]))
            ->getChildrenClassDefinitionIds(self::FOLDER_ID);

        $this->assertCount(1, $items);
    }

    public function testTheRootIsServedWithoutAPermissionOnIt(): void
    {
        $items = $this->createService($this->createFolder([]))->getChildrenClassDefinitionIds(self::ROOT_ID);

        $this->assertCount(1, $items);
    }

    /**
     * @param string[] $allowed
     */
    private function createFolder(array $allowed): Folder
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('isAllowed')
            ->willReturnCallback(static fn (string $type): bool => in_array($type, $allowed, true));
        $dao = $this->getMockBuilder(AbstractObject\Dao::class)->disableOriginalConstructor()->getMock();
        $dao->method('getClasses')->willReturn([new ClassDefinition()]);
        $folder->method('getDao')->willReturn($dao);

        return $folder;
    }

    private function createService(Folder $folder): ClassDefinitionTreeService
    {
        $elementService = $this->createMock(ElementServiceInterface::class);
        $elementService->method('getElementById')->willReturn($folder);

        $hydrator = $this->createMock(ClassDefinitionFolderItemHydratorInterface::class);
        $hydrator->method('hydrate')->willReturn($this->createStub(ClassDefinitionFolderItem::class));

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn(new User());

        return new ClassDefinitionTreeService(
            $this->createStub(ClassDefinitionRepositoryInterface::class),
            $hydrator,
            $elementService,
            $eventDispatcher,
            $this->createStub(FolderNodeHydratorInterface::class),
            $this->createStub(NodeHydratorInterface::class),
            $securityService,
        );
    }
}
