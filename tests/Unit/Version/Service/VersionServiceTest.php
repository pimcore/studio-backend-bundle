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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Version\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionParameters;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Version\Hydrator\VersionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Publisher\DataObjectVersionPublisherInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\Version as HydratedVersion;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\VersionUser;
use Pimcore\Bundle\StudioBackendBundle\Version\Service\VersionService;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Listing as VersionListing;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @internal
 */
final class VersionServiceTest extends Unit
{
    private const int VERSION_ID = 42;

    private const int ELEMENT_ID = 5;

    private const int ELEMENT_VERSION_COUNT = 10;

    private const int ELEMENT_MODIFICATION_DATE = 1700000000;

    /**
     * A prepared version (newer than the element) is published in place: the publisher gets the version to write
     * into, and the published version is the version itself, not whatever version happens to be the newest one
     * afterwards.
     */
    public function testPublishVersionPublishesAPreparedVersionItself(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion(versionCount: self::ELEMENT_VERSION_COUNT + 1, date: self::ELEMENT_MODIFICATION_DATE + 60);
        $versionElement = $this->createMock(Concrete::class);
        $versionElement->method('getId')->willReturn(self::ELEMENT_ID);
        $currentElement = $this->createCurrentElement();

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->expects($this->once())->method('getVersionById')->with(self::VERSION_ID)->willReturn($version);
        $repository->expects($this->once())
            ->method('getElementFromVersion')
            ->with($version, $user)
            ->willReturn($versionElement);
        $repository->expects($this->never())->method('getLastVersion');

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->expects($this->once())
            ->method('getElementById')
            ->with('object', self::ELEMENT_ID)
            ->willReturn($currentElement);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())
            ->method('hasElementPermission')
            ->with($currentElement, $user, ElementPermissions::PUBLISH_PERMISSION);

        $publisher = $this->createMock(DataObjectVersionPublisherInterface::class);
        $publisher->expects($this->once())->method('publish')->with($versionElement, $user, $version);

        $service = $this->createService($repository, $serviceResolver, $securityService, $publisher);

        $this->assertSame(self::VERSION_ID, $service->publishVersion(self::VERSION_ID, $user));
    }

    /**
     * An auto-save version is rewritten by the editor of its user at any time, it is published as a new version, so
     * the published version is the newest one
     */
    public function testPublishVersionOfAnAutoSaveVersionReturnsTheNewVersion(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createAutoSaveVersion();
        $versionElement = $this->createMock(Concrete::class);
        $versionElement->method('getId')->willReturn(self::ELEMENT_ID);
        $newVersion = $this->createVersion(self::VERSION_ID + 1);

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->method('getVersionById')->willReturn($version);
        $repository->method('getElementFromVersion')->willReturn($versionElement);
        $repository->expects($this->once())
            ->method('getLastVersion')
            ->with(self::ELEMENT_ID, 'object', $user)
            ->willReturn($newVersion);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createMock(Concrete::class));

        $publisher = $this->createMock(DataObjectVersionPublisherInterface::class);
        $publisher->expects($this->once())->method('publish')->with($versionElement, $user, null);

        $service = $this->createService(
            $repository,
            $serviceResolver,
            $this->createMock(SecurityServiceInterface::class),
            $publisher
        );

        $this->assertSame(self::VERSION_ID + 1, $service->publishVersion(self::VERSION_ID, $user));
    }

    /**
     * Publishing an older version is a rollback: it is published as a new version, so the history keeps the older
     * version as it was, and the published version is the newest one
     */
    public function testPublishVersionOfAnOlderVersionReturnsTheNewVersion(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion(versionCount: self::ELEMENT_VERSION_COUNT - 2, date: self::ELEMENT_MODIFICATION_DATE - 60);
        $versionElement = $this->createMock(Concrete::class);
        $versionElement->method('getId')->willReturn(self::ELEMENT_ID);
        $newVersion = $this->createVersion(self::VERSION_ID + 1);

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->method('getVersionById')->willReturn($version);
        $repository->method('getElementFromVersion')->willReturn($versionElement);
        $repository->expects($this->once())
            ->method('getLastVersion')
            ->with(self::ELEMENT_ID, 'object', $user)
            ->willReturn($newVersion);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createCurrentElement());

        $publisher = $this->createMock(DataObjectVersionPublisherInterface::class);
        $publisher->expects($this->once())->method('publish')->with($versionElement, $user, null);

        $service = $this->createService(
            $repository,
            $serviceResolver,
            $this->createMock(SecurityServiceInterface::class),
            $publisher
        );

        $this->assertSame(self::VERSION_ID + 1, $service->publishVersion(self::VERSION_ID, $user));
    }

    public function versionSelectionProvider(): array
    {
        return [
            'newer version count only' => [self::ELEMENT_VERSION_COUNT + 1, self::ELEMENT_MODIFICATION_DATE, false, true],
            'newer date only' => [self::ELEMENT_VERSION_COUNT, self::ELEMENT_MODIFICATION_DATE + 60, false, true],
            'same version count and date as the element' => [self::ELEMENT_VERSION_COUNT, self::ELEMENT_MODIFICATION_DATE, false, false],
            'auto-save version newer than the element' => [self::ELEMENT_VERSION_COUNT + 1, self::ELEMENT_MODIFICATION_DATE + 60, true, false],
        ];
    }

    /**
     * A version is published in place when it is newer than the element in its version count or its date (the
     * draft rule of the core's getLatestVersion()), but never an auto-save version; any other version is published
     * as a new version and the newest version is returned
     *
     * @dataProvider versionSelectionProvider
     */
    public function testPublishVersionSelectsTheVersionToWriteInto(
        int $versionCount,
        int $date,
        bool $autoSave,
        bool $publishedInPlace
    ): void {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion(versionCount: $versionCount, date: $date);
        $version->setAutoSave($autoSave);
        $versionElement = $this->createMock(Concrete::class);
        $versionElement->method('getId')->willReturn(self::ELEMENT_ID);

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->method('getVersionById')->willReturn($version);
        $repository->method('getElementFromVersion')->willReturn($versionElement);
        $repository->expects($publishedInPlace ? $this->never() : $this->once())
            ->method('getLastVersion')
            ->willReturn($this->createVersion(self::VERSION_ID + 1));

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createCurrentElement());

        $publisher = $this->createMock(DataObjectVersionPublisherInterface::class);
        $publisher->expects($this->once())
            ->method('publish')
            ->with($versionElement, $user, $publishedInPlace ? $version : null);

        $service = $this->createService(
            $repository,
            $serviceResolver,
            $this->createMock(SecurityServiceInterface::class),
            $publisher
        );

        $this->assertSame(
            $publishedInPlace ? self::VERSION_ID : self::VERSION_ID + 1,
            $service->publishVersion(self::VERSION_ID, $user)
        );
    }

    public function testPublishVersionRejectsElementsWithoutPublisher(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion();
        $versionElement = $this->createMock(Concrete::class);
        $versionElement->method('getId')->willReturn(self::ELEMENT_ID);

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->method('getVersionById')->willReturn($version);
        $repository->method('getElementFromVersion')->willReturn($versionElement);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createMock(Concrete::class));

        $service = $this->createService(
            $repository,
            $serviceResolver,
            $this->createMock(SecurityServiceInterface::class),
            null
        );

        $this->expectException(InvalidElementTypeException::class);
        $service->publishVersion(self::VERSION_ID, $user);
    }

    public function draftVersionProvider(): array
    {
        return [
            'newer version count' => [self::ELEMENT_VERSION_COUNT + 1, self::ELEMENT_MODIFICATION_DATE, false, true],
            'newer date' => [self::ELEMENT_VERSION_COUNT, self::ELEMENT_MODIFICATION_DATE + 60, false, true],
            'the saved state' => [self::ELEMENT_VERSION_COUNT, self::ELEMENT_MODIFICATION_DATE, false, false],
            'older version' => [self::ELEMENT_VERSION_COUNT - 1, self::ELEMENT_MODIFICATION_DATE - 60, false, false],
            'auto-save version' => [self::ELEMENT_VERSION_COUNT + 1, self::ELEMENT_MODIFICATION_DATE + 60, true, false],
        ];
    }

    /**
     * A version is listed as a draft by the rule which publishes it in place: it is newer than the saved state of
     * the element and is not an auto-save version.
     *
     * @dataProvider draftVersionProvider
     */
    public function testGetVersionsMarksVersionsNewerThanTheElementAsDraft(
        int $versionCount,
        int $date,
        bool $autoSave,
        bool $expectedDraft
    ): void {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersion(versionCount: $versionCount, date: $date);
        $version->setAutoSave($autoSave);
        $currentElement = $this->createCurrentElement();
        $currentElement->method('getScheduledTasks')->willReturn([]);

        // load() and getTotalCount() of the listing are routed through __call
        $list = $this->makeEmpty(VersionListing::class, [
            '__call' => static fn (string $method) => match ($method) {
                'load' => [$version],
                'getTotalCount' => 1,
            },
        ]);

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->method('listVersions')->willReturn($list);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->with('object', self::ELEMENT_ID)->willReturn($currentElement);

        $hydrator = $this->createMock(VersionHydratorInterface::class);
        $hydrator->expects($this->once())
            ->method('hydrate')
            ->with($version, [], self::ELEMENT_VERSION_COUNT, self::ELEMENT_MODIFICATION_DATE, $expectedDraft)
            ->willReturn($this->createHydratedVersion($expectedDraft));

        $service = $this->createService(
            $repository,
            $serviceResolver,
            $this->createMock(SecurityServiceInterface::class),
            null,
            $hydrator
        );

        $versions = $service->getVersions(
            new ElementParameters('object', self::ELEMENT_ID),
            new CollectionParameters(),
            $user
        );

        $this->assertCount(1, $versions->getItems());
        $this->assertSame($expectedDraft, $versions->getItems()[0]->isDraft());
    }

    public function testCleanupVersionsRequiresTheVersionsPermission(): void
    {
        $user = $this->createMock(UserInterface::class);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createCurrentElement());

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission): void {
                if ($permission === ElementPermissions::VERSIONS_PERMISSION) {
                    throw new ForbiddenException('versions');
                }
            }
        );

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->expects($this->never())->method('cleanupVersions');

        $service = $this->createService($repository, $serviceResolver, $securityService, null);

        $this->expectException(ForbiddenException::class);
        $service->cleanupVersions(new ElementParameters('object', self::ELEMENT_ID), $user);
    }

    public function testCleanupVersionsPassesTheActingUserToTheRepository(): void
    {
        $user = $this->createMock(UserInterface::class);
        $parameters = new ElementParameters('object', self::ELEMENT_ID);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createCurrentElement());

        $checked = [];
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use (&$checked): void {
                $checked[] = $permission;
            }
        );

        $repository = $this->createMock(VersionRepositoryInterface::class);
        $repository->expects($this->once())
            ->method('cleanupVersions')
            ->with($parameters, self::ELEMENT_MODIFICATION_DATE, $user)
            ->willReturn([1, 2]);

        $service = $this->createService($repository, $serviceResolver, $securityService, null);

        $this->assertSame([1, 2], $service->cleanupVersions($parameters, $user));
        $this->assertContains(ElementPermissions::PUBLISH_PERMISSION, $checked);
        $this->assertContains(ElementPermissions::VERSIONS_PERMISSION, $checked);
    }

    private function createService(
        VersionRepositoryInterface $repository,
        ServiceResolverInterface $serviceResolver,
        SecurityServiceInterface $securityService,
        ?DataObjectVersionPublisherInterface $publisher,
        ?VersionHydratorInterface $versionHydrator = null
    ): VersionService {
        $locator = $this->createMock(ServiceProviderInterface::class);
        $locator->expects($this->any())->method('has')->with(DataObject::class)->willReturn($publisher !== null);
        $locator->expects($this->any())->method('get')->with(DataObject::class)->willReturn($publisher);

        return new VersionService(
            $this->createMock(EventDispatcherInterface::class),
            $repository,
            $serviceResolver,
            $locator,
            $versionHydrator ?? $this->createMock(VersionHydratorInterface::class),
            $securityService
        );
    }

    private function createAutoSaveVersion(): Version
    {
        $version = $this->createVersion();
        $version->setAutoSave(true);

        return $version;
    }

    private function createVersion(int $id = self::VERSION_ID, int $versionCount = 0, int $date = 0): Version
    {
        // Version's constructor pulls its services from the container
        /** @var Version $version */
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setId($id);
        $version->setVersionCount($versionCount);
        $version->setDate($date);

        return $version;
    }

    private function createHydratedVersion(bool $draft): HydratedVersion
    {
        return new HydratedVersion(
            id: self::VERSION_ID,
            cid: self::ELEMENT_ID,
            ctype: 'object',
            note: '',
            date: self::ELEMENT_MODIFICATION_DATE,
            public: false,
            published: false,
            versionCount: self::ELEMENT_VERSION_COUNT,
            autosave: false,
            user: new VersionUser(),
            scheduled: null,
            draft: $draft
        );
    }

    private function createCurrentElement(): Concrete
    {
        $currentElement = $this->createMock(Concrete::class);
        $currentElement->method('getVersionCount')->willReturn(self::ELEMENT_VERSION_COUNT);
        $currentElement->method('getModificationDate')->willReturn(self::ELEMENT_MODIFICATION_DATE);

        return $currentElement;
    }
}
