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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Element\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Folder as AssetFolder;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder as DataObjectFolder;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function in_array;

/**
 * @internal
 */
final class ElementPlacementPermissionServiceTest extends Unit
{
    private const string KEY = 'name';

    private const int PARENT_ID = 1;

    private const int NEW_PARENT_ID = 5;

    /**
     * @var array<int, array{0: int, 1: string}> element id and permission of every check
     */
    private array $checks = [];

    /**
     * @dataProvider elementProvider
     */
    public function testRenameChecksTheRenamePermission(string $class): void
    {
        $this->check($class, ['key' => 'other']);

        $this->assertSame([[2, 'rename']], $this->checks);
    }

    /**
     * @dataProvider elementProvider
     */
    public function testMoveChecksTheElementAndCreateOnTheNewParent(string $class): void
    {
        $this->check($class, ['parentId' => self::NEW_PARENT_ID]);

        $this->assertSame([[2, 'settings'], [self::NEW_PARENT_ID, 'create']], $this->checks);
    }

    public static function elementProvider(): array
    {
        return [
            'asset' => [Asset::class],
            'document' => [Page::class],
            'data object' => [Concrete::class],
            'data object folder' => [DataObjectFolder::class],
        ];
    }

    /**
     * @dataProvider unchangedDataProvider
     */
    public function testUnchangedKeyAndParentNeedNoPermission(array $data): void
    {
        $this->check(Concrete::class, $data, ['rename', 'create', 'settings']);

        $this->assertSame([], $this->checks);
    }

    public static function unchangedDataProvider(): array
    {
        return [
            'nothing sent' => [[]],
            'same key and parent' => [['key' => self::KEY, 'parentId' => self::PARENT_ID]],
            'parent sent as string' => [['parentId' => (string) self::PARENT_ID]],
            'null values' => [['key' => null, 'parentId' => null]],
            'other fields' => [['published' => true, 'editableData' => []]],
        ];
    }

    public function testRenamePermissionIsEnoughToMoveTheElement(): void
    {
        $this->check(Asset::class, ['parentId' => self::NEW_PARENT_ID], ['settings']);

        $this->assertSame([[2, 'settings'], [2, 'rename'], [self::NEW_PARENT_ID, 'create']], $this->checks);
    }

    /**
     * @dataProvider deniedProvider
     */
    public function testMissingPermissionIsRefused(array $data, array $denied): void
    {
        $this->expectException(ForbiddenException::class);

        $this->check(Asset::class, $data, $denied);
    }

    public static function deniedProvider(): array
    {
        return [
            'rename' => [['key' => 'other'], ['rename']],
            'move: neither settings nor rename' => [['parentId' => self::NEW_PARENT_ID], ['settings', 'rename']],
            'move: no create on the new parent' => [['parentId' => self::NEW_PARENT_ID], ['create']],
            'move and rename without rename' => [
                ['parentId' => self::NEW_PARENT_ID, 'key' => 'other'],
                ['rename'],
            ],
        ];
    }

    public function testUnknownNewParentIsReported(): void
    {
        $this->expectException(NotFoundException::class);

        $this->check(Asset::class, ['parentId' => 99]);
    }

    /**
     * @dataProvider treeSettingsProvider
     */
    public function testTreeSettingsRequireTheSettingsPermission(string $class, array $data): void
    {
        $this->check($class, $data);

        $this->assertSame([[2, 'settings']], $this->checks);
    }

    /**
     * @dataProvider treeSettingsProvider
     */
    public function testTreeSettingsAreRefusedWithoutTheSettingsPermission(string $class, array $data): void
    {
        $this->expectException(ForbiddenException::class);

        $this->check($class, $data, ['settings']);
    }

    public static function treeSettingsProvider(): iterable
    {
        $locks = [
            'lock' => ['locked' => 'self'],
            'unlock' => ['locked' => null],
            'unlock the subtree' => ['locked' => 'unlockPropagate'],
        ];
        $positions = [
            'position' => ['index' => 0],
            'sort method' => ['childrenSortBy' => 'index'],
            'sort order' => ['childrenSortOrder' => 'DESC'],
        ];
        $elements = [
            'data object' => Concrete::class,
            'data object folder' => DataObjectFolder::class,
            'document' => Page::class,
            'document folder' => DocumentFolder::class,
        ];

        foreach ($elements as $element => $class) {
            foreach ($locks + $positions as $change => $data) {
                yield $element . ': ' . $change => [$class, $data];
            }
        }

        foreach (['asset' => Asset::class, 'asset folder' => AssetFolder::class] as $element => $class) {
            foreach ($locks as $change => $data) {
                yield $element . ': ' . $change => [$class, $data];
            }
        }
    }

    /**
     * Assets have no position and no children sort, so nothing is written for these names.
     */
    public function testPositionAndSortOfAssetsAreNotChecked(): void
    {
        $this->check(
            Asset::class,
            ['index' => 0, 'childrenSortBy' => 'index', 'childrenSortOrder' => 'DESC'],
            ['settings']
        );

        $this->assertSame([], $this->checks);
    }

    public function testTreeSettingsAreCheckedTogetherWithKeyAndParent(): void
    {
        $this->check(Page::class, ['parentId' => self::NEW_PARENT_ID, 'index' => 1]);

        $this->assertSame([[2, 'settings'], [2, 'settings'], [self::NEW_PARENT_ID, 'create']], $this->checks);
    }

    /**
     * A move with `rename` alone is allowed, a new position is not.
     */
    public function testRenamePermissionIsNotEnoughToSetThePosition(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->check(Concrete::class, ['parentId' => self::NEW_PARENT_ID, 'index' => 1], ['settings']);
    }

    /**
     * @dataProvider lockedDataProvider
     */
    public function testLockedElementIsNeitherRenamedNorMoved(string $class, array $data): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Element 2 is locked');

        $this->check($class, $data, locked: true);
    }

    public static function lockedDataProvider(): iterable
    {
        foreach (self::elementProvider() as $name => [$class]) {
            yield $name . ' renamed' => [$class, ['key' => 'other']];
            yield $name . ' moved' => [$class, ['parentId' => self::NEW_PARENT_ID]];
            // unlocking and moving in one request does not get around the check, it runs before the patch
            yield $name . ' unlocked and moved' => [$class, ['locked' => false, 'parentId' => self::NEW_PARENT_ID]];
        }
    }

    /**
     * @dataProvider elementProvider
     */
    public function testLockedElementMayBeChangedWithoutRenameOrMove(string $class): void
    {
        $this->check($class, ['key' => self::KEY, 'parentId' => self::PARENT_ID, 'locked' => false], locked: true);

        $this->assertSame([[2, 'settings']], $this->checks);
    }

    /**
     * The missing permission is reported first, a user who may not rename is not told about the lock.
     */
    public function testMissingPermissionIsReportedBeforeTheLock(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('denied');

        $this->check(Page::class, ['key' => 'other'], ['rename'], true);
    }

    private function check(string $class, array $data, array $denied = [], bool $locked = false): void
    {
        $element = $this->element($class, 2, $locked);
        $parent = $this->element($class, self::NEW_PARENT_ID);

        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => function (
                ElementInterface $checked,
                UserInterface $user,
                string $permission
            ) use ($denied): void {
                $this->checks[] = [$checked->getId(), $permission];
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException('denied');
                }
            },
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => static fn (string $type, int $id) => $id === self::NEW_PARENT_ID ? $parent : null,
        ]);

        (new ElementPlacementPermissionService($securityService, $serviceResolver))
            ->checkPlacementPermissions($element, $data, $this->makeEmpty(UserInterface::class));
    }

    private function element(string $class, int $id, bool $locked = false): ElementInterface
    {
        return $this->makeEmpty($class, [
            'getId' => $id,
            'isLocked' => $locked,
            'getParentId' => self::PARENT_ID,
            'getKey' => self::KEY,
        ]);
    }
}
