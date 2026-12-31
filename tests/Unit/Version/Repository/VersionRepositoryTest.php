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

use const E_USER_DEPRECATED;
use Codeception\Test\Unit;
use Error;
use Pimcore\Bundle\StaticResolverBundle\Models\Version\VersionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContext;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Version\MappedParameter\UpdateVersionParameter;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepository;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface;
use Pimcore\Model\Version\Dao as VersionDao;
use Pimcore\Model\Version\Listing as VersionListing;
use ReflectionClass;
use ReflectionMethod;
use function error_reporting;
use function restore_error_handler;
use function set_error_handler;

final class VersionRepositoryTest extends Unit
{
    private McpCallContext $mcpCallContext;

    private VersionRepository $repository;

    protected function _before(): void
    {
        $this->mcpCallContext = new McpCallContext();
        $this->repository = new VersionRepository(
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(VersionResolverInterface::class),
            $this->mcpCallContext,
        );
    }

    public function testOutsideMcpTheCoauthorFieldsAreStillAppliedWithADeprecation(): void
    {
        $version = $this->version('old-type', 'old');
        $deprecations = [];

        $this->withDeprecations($deprecations, function () use ($version): void {
            $this->update($version, new UpdateVersionParameter(coauthorType: 'agent', coauthor: 'someone'));
        });

        $this->assertSame('agent', $version->getCoauthorType());
        $this->assertSame('someone', $version->getCoauthor());
        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('2027.1', $deprecations[0]);
        $this->assertStringContainsString('platform-version/issues/814', $deprecations[0]);
    }

    public function testOutsideMcpTheReservedMcpServerTypeIsRejected(): void
    {
        $version = $this->version('agent', 'someone');
        $deprecations = [];

        try {
            $this->withDeprecations($deprecations, function () use ($version): void {
                $this->update($version, new UpdateVersionParameter(coauthorType: 'mcp-server', coauthor: 'x'));
            });
            $this->fail('The reserved type must be rejected');
        } catch (InvalidArgumentException) {
            $this->assertSame('agent', $version->getCoauthorType());
            $this->assertSame('someone', $version->getCoauthor());
        }
    }

    public function testOutsideMcpAnEmptyStringStillClearsTheCoauthor(): void
    {
        $version = $this->version('agent', 'someone');
        $deprecations = [];

        $this->withDeprecations($deprecations, function () use ($version): void {
            $this->update($version, new UpdateVersionParameter(coauthorType: '', coauthor: ''));
        });

        $this->assertNull($version->getCoauthorType());
        $this->assertNull($version->getCoauthor());
    }

    public function testInsideMcpTheCoauthorFieldsAreIgnored(): void
    {
        $version = $this->version('mcp-server', 'pme-test');
        $deprecations = [];

        $this->withDeprecations($deprecations, function () use ($version): void {
            $this->mcpCallContext->run(fn () => $this->update(
                $version,
                new UpdateVersionParameter(note: 'a note', coauthorType: '', coauthor: 'forged')
            ));
        });

        $this->assertSame('mcp-server', $version->getCoauthorType());
        $this->assertSame('pme-test', $version->getCoauthor());
        $this->assertSame('a note', $version->getNote());
        $this->assertSame([], $deprecations);
    }

    public function testWithoutCoauthorFieldsThereIsNoDeprecation(): void
    {
        $version = $this->version('agent', 'someone');
        $deprecations = [];

        $this->withDeprecations($deprecations, function () use ($version): void {
            $this->update($version, new UpdateVersionParameter(note: 'n'));
        });

        $this->assertSame([], $deprecations);
        $this->assertSame('agent', $version->getCoauthorType());
    }

    /**
     * Version is final and needs the kernel container in its constructor and in save(): build it without
     * the constructor and let the persisting save() fail, the fields are applied before it.
     */
    private function version(string $type, string $coauthor): Version
    {
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setCoauthorType($type);
        $version->setCoauthor($coauthor);

        return $version;
    }

    private function update(Version $version, UpdateVersionParameter $parameter): void
    {
        try {
            $this->repository->updateVersion($version, $parameter);
        } catch (Error) {
            // save() needs the kernel container; the coauthor fields are already applied by then
        }
    }

    public function testElementFromVersionChecksModuleAndWorkspacePermission(): void
    {
        $user = $this->createMock(UserInterface::class);
        $element = $this->createMock(Concrete::class);
        $version = $this->createVersionWithData($element);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())->method('hasElementModulePermission')->with($element, $user);
        $securityService->expects($this->once())
            ->method('hasElementPermission')
            ->with($element, $user, ElementPermissions::VERSIONS_PERMISSION);

        $repository = new VersionRepository(
            $securityService,
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->assertSame($element, $repository->getElementFromVersion($version, $user));
    }

    public function testElementFromVersionIsDeniedWithoutTheModulePermission(): void
    {
        $user = $this->createMock(UserInterface::class);
        $version = $this->createVersionWithData($this->createMock(Concrete::class));

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('hasElementModulePermission')
            ->willThrowException(new ForbiddenException('User does not have permission: objects'));
        $securityService->expects($this->never())->method('hasElementPermission');

        $repository = new VersionRepository(
            $securityService,
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->expectException(ForbiddenException::class);
        $repository->getElementFromVersion($version, $user);
    }

    public function testElementFromAnotherUsersAutoSaveIsDeniedBeforeAnyElementIsLoaded(): void
    {
        $element = $this->createMock(Concrete::class);
        $version = $this->createVersionWithData($element)->setAutoSave(true);
        $this->setVersionUserId($version, 99);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->never())->method('hasElementModulePermission');
        $securityService->expects($this->never())->method('hasElementPermission');

        $repository = new VersionRepository(
            $securityService,
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->expectException(ForbiddenException::class);
        $repository->getElementFromVersion($version, $this->userWithId(7));
    }

    public function testElementFromAnAutoSaveWithoutAUserIsDenied(): void
    {
        $version = $this->createVersionWithData($this->createMock(Concrete::class))->setAutoSave(true);

        $repository = new VersionRepository(
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->expectException(ForbiddenException::class);
        $repository->getElementFromVersion($version, $this->userWithId(7));
    }

    public function testElementFromTheUsersOwnAutoSaveIsReturned(): void
    {
        $element = $this->createMock(Concrete::class);
        $version = $this->createVersionWithData($element)->setAutoSave(true);
        $this->setVersionUserId($version, 7);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())->method('hasElementPermission')
            ->with($element, $this->anything(), ElementPermissions::VERSIONS_PERMISSION);

        $repository = new VersionRepository(
            $securityService,
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->assertSame($element, $repository->getElementFromVersion($version, $this->userWithId(7)));
    }

    public function testElementFromAnotherUsersRegularVersionIsStillReturned(): void
    {
        $element = $this->createMock(Concrete::class);
        $version = $this->createVersionWithData($element)->setAutoSave(false);
        $this->setVersionUserId($version, 99);

        $repository = new VersionRepository(
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(VersionResolverInterface::class),
            $this->mcpCallContext,
        );

        $this->assertSame($element, $repository->getElementFromVersion($version, $this->userWithId(7)));
    }

    private function userWithId(int $id): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function setVersionUserId(Version $version, int $userId): void
    {
        // setUserId() would load the user from the database, so write the property directly
        (new ReflectionClass(Version::class))->getProperty('userId')->setValue($version, $userId);
    }

    /**
     * Version is final and its constructor needs the kernel: build it without the constructor.
     */
    private function createVersionWithData(Concrete $element): Version
    {
        /** @var Version $version */
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();

        return $version->setData($element);
    }

    public function testCleanupDeletesOnlyOwnAutoSavesAndOlderVersionsAndNeverTheModificationDateVersion(): void
    {
        $modificationDate = 1700000000;
        $userId = 7;
        $deletedIds = [];
        $ownAutoSave = $this->cleanupVersion(11, $modificationDate + 100, true, $userId, $deletedIds);
        $foreignAutoSave = $this->cleanupVersion(12, $modificationDate + 50, true, 99, $deletedIds);
        $older = $this->cleanupVersion(13, $modificationDate - 100, false, 99, $deletedIds);
        $atModificationDate = $this->cleanupVersion(14, $modificationDate, false, $userId, $deletedIds);

        $listing = new class([$ownAutoSave, $foreignAutoSave, $older, $atModificationDate]) extends VersionListing {
            public string $capturedCondition = '';

            public array $capturedParams = [];

            public function __construct(private readonly array $versions)
            {
            }

            public function setCondition(string $condition, float|array|bool|int|string|null $conditionVariables = null): static
            {
                $this->capturedCondition = $condition;
                $this->capturedParams = (array) $conditionVariables;

                return $this;
            }

            public function setOrderKey(array|string $orderKey, bool $quote = true): static
            {
                return $this;
            }

            public function setOrder(array|string $order): static
            {
                return $this;
            }

            public function __call($method, $args): mixed
            {
                return $this->versions;
            }
        };

        // Without an injectable listing the repository would build a real listing that needs the database
        $this->assertGreaterThanOrEqual(
            4,
            (new ReflectionMethod(VersionRepository::class, '__construct'))->getNumberOfParameters(),
            'VersionRepository must accept a version listing factory so cleanupVersions() can be tested'
        );

        $repository = new VersionRepository(
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(VersionResolverInterface::class),
            $this->mcpCallContext,
            static fn (): VersionListing => $listing,
        );
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn($userId);

        $result = $repository->cleanupVersions(new ElementParameters('object', 5), $modificationDate, $user);

        $this->assertSame([11, 13], $result);
        $this->assertSame([11, 13], $deletedIds);
        $this->assertStringContainsString('autoSave = 1 AND userId = ?', $listing->capturedCondition);
        $this->assertSame([5, 'object', $modificationDate, $userId], $listing->capturedParams);
    }

    /**
     * Version is final: build a real one without the kernel and record delete() through its storage adapter.
     *
     * @param list<int> $deletedIds
     */
    private function cleanupVersion(
        int $id,
        int $date,
        bool $autoSave,
        int $userId,
        array &$deletedIds
    ): Version {
        /** @var Version $version */
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setId($id)->setDate($date)->setAutoSave($autoSave);

        $adapter = $this->createMock(VersionStorageAdapterInterface::class);
        $adapter->method('delete')->willReturnCallback(
            static function () use ($id, &$deletedIds): void {
                $deletedIds[] = $id;
            }
        );
        $dao = $this->createMock(VersionDao::class);
        $dao->method('isBinaryHashInUse')->willReturn(false);

        $reflection = new ReflectionClass(Version::class);
        // setUserId() would load the user from the database, so write the property directly
        $reflection->getProperty('userId')->setValue($version, $userId);
        $reflection->getProperty('storageAdapter')->setValue($version, $adapter);
        // Skip the event dispatcher (needs the kernel container) by marking the delete events as dispatching
        $reflection->getProperty('activeDispatchingEvents')->setValue($version, [
            'pimcore.version.preDelete' => true,
            'pimcore.version.postDelete' => true,
        ]);
        $version->setDao($dao);

        return $version;
    }

    /**
     * @param list<string> $messages
     */
    private function withDeprecations(array &$messages, callable $callback): void
    {
        $previousLevel = error_reporting(-1);
        set_error_handler(static function (int $errno, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            restore_error_handler();
            error_reporting($previousLevel);
        }
    }
}
