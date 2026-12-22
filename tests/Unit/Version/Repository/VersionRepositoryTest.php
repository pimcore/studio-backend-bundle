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
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepository;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version\Dao as VersionDao;
use Pimcore\Model\Version\Listing\Dao as VersionListingDao;
use Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface;
use Pimcore;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Listing as VersionListing;

/**
 * @internal
 */
final class VersionRepositoryTest extends Unit
{
    private ?KernelInterface $previousKernel = null;

    private const int USER_ID = 3;

    private const int OTHER_USER_ID = 9;

    private const int MODIFICATION_DATE = 1700000000;

    public function testCleanupVersionsDeletesOnlyOwnAutosavesAndOlderVersions(): void
    {
        $this->bootEventDispatcher();
        $own = $this->createVersion(1, true, self::USER_ID, self::MODIFICATION_DATE - 10, true);
        $foreign = $this->createVersion(2, true, self::OTHER_USER_ID, self::MODIFICATION_DATE - 10, false);
        $older = $this->createVersion(3, false, self::USER_ID, self::MODIFICATION_DATE - 20, true);
        $current = $this->createVersion(4, false, self::USER_ID, self::MODIFICATION_DATE, false);

        // quoting an identifier needs a database connection, which the Unit suite does not have
        $listing = new class () extends VersionListing {
            public function quoteIdentifier(string $value): string
            {
                return '`' . $value . '`';
            }
        };
        $dao = $this->createMock(VersionListingDao::class);
        $dao->method('load')->willReturn([$own, $foreign, $older, $current]);
        $listing->setDao($dao);
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(self::USER_ID);

        $repository = new VersionRepository(
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(VersionResolverInterface::class),
            static fn (): VersionListing => $listing
        );

        $deleted = $repository->cleanupVersions(
            new ElementParameters('object', 5),
            self::MODIFICATION_DATE,
            $user
        );

        $this->assertSame([1, 3], $deleted);
        $this->assertStringContainsString('autoSave = 0 OR (autoSave = 1 AND userId = ?)', $listing->getCondition());
        $this->assertSame(self::USER_ID, $listing->getConditionVariables()[3]);
    }

    public function testCleanupVersionsKeepsVersionsNewerThanModificationDate(): void
    {
        $this->bootEventDispatcher();
        $older = $this->createVersion(3, false, self::USER_ID, self::MODIFICATION_DATE - 20, true);
        $newer = $this->createVersion(5, false, self::USER_ID, self::MODIFICATION_DATE + 50, false);
        $newerOwnAutosave = $this->createVersion(6, true, self::USER_ID, self::MODIFICATION_DATE + 60, false);

        $listing = new class () extends VersionListing {
            public function quoteIdentifier(string $value): string
            {
                return '`' . $value . '`';
            }
        };
        $dao = $this->createMock(VersionListingDao::class);
        $dao->method('load')->willReturn([$older, $newer, $newerOwnAutosave]);
        $listing->setDao($dao);
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(self::USER_ID);

        $repository = new VersionRepository(
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(VersionResolverInterface::class),
            static fn (): VersionListing => $listing
        );

        $deleted = $repository->cleanupVersions(
            new ElementParameters('object', 5),
            self::MODIFICATION_DATE,
            $user
        );

        $this->assertSame([3], $deleted);
    }

    private function createVersion(int $id, bool $autoSave, int $userId, int $date, bool $expectDelete): Version
    {
        // Version's constructor pulls its services from the container, so build it without it
        /** @var Version $version */
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setId($id);
        $version->setAutoSave($autoSave);
        (new ReflectionProperty(Version::class, 'userId'))->setValue($version, $userId);
        $version->setDate($date);

        // delete() is observed through its DAO and storage adapter
        $adapter = $this->createMock(VersionStorageAdapterInterface::class);
        (new ReflectionProperty(Version::class, 'storageAdapter'))->setValue($version, $adapter);

        $dao = $this->createMock(VersionDao::class);
        $dao->method('isBinaryHashInUse')->willReturn(false);
        if ($expectDelete) {
            $dao->expects($this->once())->method('delete');
        } else {
            $dao->expects($this->never())->method('delete');
        }
        $version->setDao($dao);

        return $version;
    }

    private function bootEventDispatcher(): void
    {
        $property = new ReflectionProperty(Pimcore::class, 'kernel');
        $previous = $property->getValue();
        $this->addToAssertionCount(0);

        $container = new Container();
        $container->set('event_dispatcher', new EventDispatcher());
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        Pimcore::setKernel($kernel);

        $this->previousKernel = $previous;
    }

    protected function _after(): void
    {
        if ($this->previousKernel !== null) {
            (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        }
    }
}
