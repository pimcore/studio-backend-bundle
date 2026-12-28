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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\RecycleBin\Service;

use Codeception\Stub\Expected;
use Codeception\Stub\StubMarshaler;
use Codeception\Test\Unit;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\RecycleBin\ItemResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Version\VersionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Hydrator\RelocatedItemHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Schema\RelocatedItem;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RestoreContextInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RestoreItemService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Model\Asset;
use Pimcore\Model\Document\Listing as DocumentListing;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class RestoreItemServiceTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testRestoreItemThrowsNotFoundForAMissingItem(): void
    {
        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => null]),
        );

        $this->expectException(NotFoundException::class);
        $service->restoreItem(999);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemReturnsTheHydratedRelocatedElements(): void
    {
        $element = $this->makeEmpty(Asset::class);
        $relocatedItem = new RelocatedItem(83, 'asset', '/__restored/image.jpg');

        $restoreContext = $this->createMock(RestoreContextInterface::class);
        $restoreContext->method('getRelocatedElements')->willReturn([$element]);

        $hydrator = $this->createMock(RelocatedItemHydratorInterface::class);
        $hydrator->expects($this->once())->method('hydrate')->with($element)->willReturn($relocatedItem);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(),
            relocatedItemHydrator: $hydrator,
            restoreContext: $restoreContext,
        );

        $this->assertSame([$relocatedItem], $service->restoreItem(42));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemRunsTheRestoreInTheContextOfTheGivenUser(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $calls = [];

        $restoreContext = $this->createMock(RestoreContextInterface::class);
        $restoreContext->method('start')->willReturnCallback(
            function (UserInterface $contextUser, string $originalPath) use (&$calls, $user): void {
                $this->assertSame($user, $contextUser);
                $this->assertSame('/deleted/image.jpg', $originalPath);
                $calls[] = 'start';
            }
        );
        $restoreContext->method('getRelocatedElements')->willReturn([]);
        $restoreContext->method('clear')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'clear';
        });

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->never())->method('getCurrentUser');

        $service = $this->createService(
            itemResolver: $this->createItemResolver(static function () use (&$calls): void {
                $calls[] = 'restore';
            }),
            restoreContext: $restoreContext,
            securityService: $securityService,
        );

        $this->assertSame([], $service->restoreItem(42, $user));
        $this->assertSame(['start', 'restore', 'clear'], $calls);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemUsesTheCurrentUserByDefault(): void
    {
        $user = $this->makeEmpty(UserInterface::class);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())->method('getCurrentUser')->willReturn($user);

        $restoreContext = $this->createMock(RestoreContextInterface::class);
        $restoreContext->expects($this->once())->method('start')->with($user, '/deleted/image.jpg');
        $restoreContext->method('getRelocatedElements')->willReturn([]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(),
            restoreContext: $restoreContext,
            securityService: $securityService,
        );

        $service->restoreItem(42);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemDeniedWithoutPublishOnParent(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => static function (): void {
                throw new ForbiddenException('denied');
            },
        ]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(Expected::never(), $parent),
            securityService: $securityService,
        );

        $this->expectException(ForbiddenException::class);
        $service->restoreItem(42, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemAllowedWithPublishOnParent(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $user = $this->makeEmpty(UserInterface::class);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => Expected::never(),
            'hasElementPermission' => Expected::once(
                function ($checked, $checkedUser, $permission) use ($parent, $user): void {
                    $this->assertSame($parent, $checked);
                    $this->assertSame($user, $checkedUser);
                    $this->assertSame(ElementPermissions::PUBLISH_PERMISSION, $permission);
                }
            ),
        ]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(Expected::once(), $parent),
            securityService: $securityService,
        );

        $service->restoreItem(42, $user);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemChecksTheParentForTheCurrentUserByDefault(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $user = $this->makeEmpty(UserInterface::class);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $user,
            'hasElementPermission' => Expected::once(
                function ($checked, $checkedUser) use ($parent, $user): void {
                    $this->assertSame($parent, $checked);
                    $this->assertSame($user, $checkedUser);
                }
            ),
        ]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(parent: $parent),
            securityService: $securityService,
        );

        $service->restoreItem(42);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemLeavesAMissingParentToTheFallbackFolder(): void
    {
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => Expected::never(),
        ]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(Expected::once()),
            securityService: $securityService,
        );

        $service->restoreItem(42, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     *
     * @dataProvider restoreFailureProvider
     */
    #[DataProvider('restoreFailureProvider')]
    public function testRestoreItemMapsTheFailureToAnErrorKeyAndClearsTheContext(
        Exception $failure,
        HttpResponseErrorKeys $expectedKey
    ): void {
        $restoreContext = $this->createMock(RestoreContextInterface::class);
        $restoreContext->expects($this->once())->method('clear');

        $service = $this->createService(
            itemResolver: $this->createItemResolver(static function () use ($failure): void {
                throw $failure;
            }),
            restoreContext: $restoreContext,
        );

        try {
            $service->restoreItem(42, $this->makeEmpty(UserInterface::class));
            $this->fail('EnvironmentException expected');
        } catch (EnvironmentException $exception) {
            $this->assertSame($expectedKey->value, $exception->getErrorKey());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public static function restoreFailureProvider(): array
    {
        $missingParent = HttpResponseErrorKeys::RECYCLE_BIN_RESTORE_MISSING_PARENT;

        return [
            'data object without parent id' => [
                new Exception('ParentID is mandatory and can´t be null. If you want to add the element ...'),
                $missingParent,
            ],
            'asset or document with a deleted parent' => [new Exception('ParentID not found.'), $missingParent],
            'fallback folder not allowed' => [
                new EnvironmentException('Missing publish permission', $missingParent->value),
                $missingParent,
            ],
            'other api failure' => [
                new EnvironmentException('Something else'),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE,
            ],
            'other failure' => [
                new Exception('Not sufficient permissions'),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE,
            ],
        ];
    }

    /**
     * @throws Exception
     *
     * @dataProvider versioningStateProvider
     */
    #[DataProvider('versioningStateProvider')]
    public function testRestoreItemLeavesTheVersioningStateAsItWasWhenTheRestoreFails(bool $versioningEnabled): void
    {
        $enabled = $versioningEnabled;
        $versionResolver = $this->makeEmpty(VersionResolverInterface::class, [
            'isEnabled' => static function () use (&$enabled): bool {
                return $enabled;
            },
            'enable' => static function () use (&$enabled): void {
                $enabled = true;
            },
            'disable' => static function () use (&$enabled): void {
                $enabled = false;
            },
        ]);

        $service = $this->createService(
            itemResolver: $this->createItemResolver(static function () use (&$enabled): void {
                $enabled = false;

                throw new Exception('Missing publish permission');
            }),
            versionResolver: $versionResolver,
        );

        try {
            $service->restoreItem(42, $this->makeEmpty(UserInterface::class));
            $this->fail('EnvironmentException expected');
        } catch (EnvironmentException) {
            $this->assertSame($versioningEnabled, $enabled);
        }
    }

    public static function versioningStateProvider(): array
    {
        return [
            'versioning enabled' => [true],
            'versioning disabled' => [false],
        ];
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemRefusedWhenElementStillExists(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent, 'getId' => 5]);
        $item = $this->make(Item::class, [
            'path' => '/deleted/image.jpg',
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::never(),
        ]);
        $elementService = $this->makeEmpty(ElementServiceInterface::class, [
            'getElementById' => $this->makeEmpty(ElementInterface::class, ['getId' => 5]),
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            elementService: $elementService,
        );

        $this->expectException(EnvironmentException::class);
        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemAllowedWhenElementNoLongerExists(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent, 'getId' => 5]);
        $item = $this->make(Item::class, [
            'path' => '/deleted/image.jpg',
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::once(),
        ]);
        $elementService = $this->makeEmpty(ElementServiceInterface::class, [
            'getElementById' => static function () {
                throw new NotFoundException('document', 5);
            },
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            elementService: $elementService,
        );

        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemRefusedWhenStoredChildStillExists(): void
    {
        $parent = $this->make(Page::class);
        $child = $this->make(Page::class, ['getId' => 6, 'getChildren' => (new DocumentListing())->setDocuments([])]);
        $element = $this->make(Page::class, [
            'getId' => 5,
            'getParent' => $parent,
            'getChildren' => (new DocumentListing())->setDocuments([$child]),
        ]);
        $item = $this->make(Item::class, [
            'path' => '/deleted/page',
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::never(),
        ]);
        $elementService = $this->makeEmpty(ElementServiceInterface::class, [
            'getElementById' => function (string $type, int $id) {
                if ($id === 6) {
                    return $this->makeEmpty(ElementInterface::class, ['getId' => 6]);
                }

                throw new NotFoundException($type, $id);
            },
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            elementService: $elementService,
        );

        $this->expectException(EnvironmentException::class);
        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    private function createItemResolver(
        callable|StubMarshaler|null $restore = null,
        ?ElementInterface $parent = null
    ): ItemResolverInterface {
        return $this->makeEmpty(ItemResolverInterface::class, [
            'getById' => $this->make(Item::class, [
                'path' => '/deleted/image.jpg',
                'getElement' => $this->makeEmpty(ElementInterface::class, ['getParent' => $parent]),
                'restore' => $restore ?? static function (): void {
                },
            ]),
        ]);
    }

    /**
     * @throws Exception
     */
    private function createService(
        ?ItemResolverInterface $itemResolver = null,
        ?RelocatedItemHydratorInterface $relocatedItemHydrator = null,
        ?RestoreContextInterface $restoreContext = null,
        ?SecurityServiceInterface $securityService = null,
        ?VersionResolverInterface $versionResolver = null,
        ?ElementServiceInterface $elementService = null,
    ): RestoreItemService {
        return new RestoreItemService(
            $itemResolver ?? $this->makeEmpty(ItemResolverInterface::class),
            $relocatedItemHydrator ?? $this->makeEmpty(RelocatedItemHydratorInterface::class),
            $restoreContext ?? $this->makeEmpty(RestoreContextInterface::class, ['getRelocatedElements' => []]),
            $securityService ?? $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
            $versionResolver ?? $this->makeEmpty(VersionResolverInterface::class),
            $elementService ?? $this->makeEmpty(ElementServiceInterface::class),
        );
    }
}
