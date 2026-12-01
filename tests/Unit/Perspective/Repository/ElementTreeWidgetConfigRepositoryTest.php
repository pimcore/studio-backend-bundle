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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Perspective\Repository;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Icon\Service\IconServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Repository\ElementTreeWidgetConfigRepository;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Schema\SaveElementTreeWidgetConfig;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\Widget\TreeContextPermissionsServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\WidgetValidationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\ElementTreeWidgets;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\Perspectives;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Util\Config\ConfigKeyMapperInterface;
use Pimcore\Config\LocationAwareConfigRepository;
use ReflectionProperty;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use function array_column;
use function array_merge;

/**
 * @internal
 */
final class ElementTreeWidgetConfigRepositoryTest extends Unit
{
    private const ID = 'pme_widget';

    private const FILE = LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG;

    private const STORE = LocationAwareConfigRepository::LOCATION_SETTINGS_STORE;

    private const DISABLED = LocationAwareConfigRepository::LOCATION_DISABLED;

    /**
     * @dataProvider readOnlyProvider
     *
     * @throws Exception
     */
    public function testUpdateIsRefusedForReadOnlyConfiguration(string $id, string $writeTarget, ?string $source): void
    {
        $storage = $this->createStorage($writeTarget, $source);
        $storage->expects($this->never())->method('saveConfig');

        $this->expectException(NotWriteableException::class);

        $this->createRepository($storage, $id)->updateConfiguration(['id' => $id]);
    }

    /**
     * @dataProvider readOnlyProvider
     *
     * @throws Exception
     */
    public function testDeleteIsRefusedForReadOnlyConfiguration(string $id, string $writeTarget, ?string $source): void
    {
        $storage = $this->createStorage($writeTarget, $source);
        $storage->expects($this->never())->method('deleteData');

        $this->expectException(NotWriteableException::class);

        $this->createRepository($storage, $id)->deleteConfiguration($id);
    }

    public static function readOnlyProvider(): array
    {
        $cases = [
            'defined in a config file' => [self::ID, self::STORE, self::FILE],
            'write target disabled, existing' => [self::ID, self::DISABLED, self::STORE],
        ];
        foreach (ElementTreeWidgets::values() as $builtIn) {
            $cases['built-in ' . $builtIn] = [$builtIn, self::STORE, null];
            $cases['built-in ' . $builtIn . ' with a stored entry'] = [$builtIn, self::STORE, self::STORE];
        }

        return $cases;
    }

    /**
     * @throws Exception
     */
    public function testCreateIsRefusedWhenWriteTargetIsDisabled(): void
    {
        $storage = $this->createStorage(self::DISABLED, null);
        $storage->expects($this->never())->method('saveConfig');

        $this->expectException(NotWriteableException::class);

        $this->createRepository($storage, self::ID)->createConfiguration(['id' => self::ID, 'name' => 'new']);
    }

    /**
     * @throws Exception
     */
    public function testWriteableConfigurationsAreCreatedAndUpdated(): void
    {
        $storage = $this->createStorage(self::STORE, null);
        $storage->expects($this->once())->method('saveConfig')->with(self::ID);
        $this->createRepository($storage, self::ID)->createConfiguration(['id' => self::ID, 'name' => 'new']);

        $storage = $this->createStorage(self::STORE, self::STORE);
        $storage->expects($this->once())->method('saveConfig')->with(self::ID);
        $this->createRepository($storage, self::ID)->updateConfiguration(['id' => self::ID]);
    }

    /**
     * @throws Exception
     */
    public function testStoredConfigurationIsDeletedFromItsDataSource(): void
    {
        $storage = $this->createStorage(self::STORE, self::STORE);
        $storage->expects($this->once())->method('deleteData')->with(self::ID, self::STORE);

        $this->createRepository($storage, self::ID)->deleteConfiguration(self::ID);
    }

    /**
     * @throws Exception
     */
    public function testDeletingUnknownConfigurationIsNotFound(): void
    {
        $storage = $this->createStorage(self::STORE, null);
        $storage->expects($this->never())->method('deleteData');

        $this->expectException(NotFoundException::class);

        $this->createRepository($storage, self::ID)->deleteConfiguration(self::ID);
    }

    /**
     * An entry stored under a built-in ID would list that widget twice.
     *
     * @throws Exception
     */
    public function testListSkipsStoredEntriesOfBuiltInIds(): void
    {
        $storage = $this->createStorage(self::STORE, self::STORE);
        $storage->method('fetchAllKeys')->willReturn(array_merge(ElementTreeWidgets::values(), [self::ID]));

        $configurations = $this->createRepository($storage, self::ID)->listConfigurations();

        $this->assertSame(
            array_merge(ElementTreeWidgets::values(), [self::ID]),
            array_column($configurations, 'id')
        );
    }

    /**
     * Writeability is decided by the real core logic, only reading and writing is stubbed.
     *
     * @throws Exception
     */
    private function createStorage(string $writeTarget, ?string $source): LocationAwareConfigRepository
    {
        $storageConfig = [
            LocationAwareConfigRepository::WRITE_TARGET => [
                LocationAwareConfigRepository::TYPE => $writeTarget,
                LocationAwareConfigRepository::OPTIONS => [
                    LocationAwareConfigRepository::DIRECTORY => '/pme-missing-config-directory',
                ],
            ],
        ];

        $storage = $this->getMockBuilder(LocationAwareConfigRepository::class)
            ->setConstructorArgs([[], 'pme_scope', $storageConfig])
            ->onlyMethods(['loadConfigByKey', 'saveConfig', 'deleteData', 'fetchAllKeys'])
            ->getMock();
        $storage->method('loadConfigByKey')->willReturn(
            [$source === null ? null : ['name' => 'stored'], $source]
        );

        return $storage;
    }

    /**
     * @throws Exception
     */
    private function createRepository(
        LocationAwareConfigRepository $storage,
        string $id
    ): ElementTreeWidgetConfigRepository {
        $icon = new ElementIcon('name', 'area-brick');
        $builtIns = [];
        foreach (ElementTreeWidgets::values() as $builtIn) {
            $builtIns[$builtIn] = ['id' => $builtIn];
        }

        $repository = new ElementTreeWidgetConfigRepository(
            $this->makeEmpty(ConfigKeyMapperInterface::class, [
                'mapKeysForApp' => static fn (array $data): array => $data,
                'mapKeysForConfig' => static fn (array $data): array => $data,
            ]),
            $this->makeEmpty(IconServiceInterface::class, ['getIconForValue' => $icon]),
            $this->makeEmpty(NormalizerInterface::class, ['normalize' => ['name' => 'changed']]),
            $this->makeEmpty(TreeContextPermissionsServiceInterface::class, ['list' => []]),
            $this->makeEmpty(WidgetValidationServiceInterface::class, [
                'validateWidgetConfigData' => new SaveElementTreeWidgetConfig($id, 'changed', $icon, []),
            ]),
            [],
            [],
            [Perspectives::DEFAULT_ID->value => ['widgetsLeft' => $builtIns]]
        );
        (new ReflectionProperty($repository, 'repository'))->setValue($repository, $storage);

        return $repository;
    }
}
