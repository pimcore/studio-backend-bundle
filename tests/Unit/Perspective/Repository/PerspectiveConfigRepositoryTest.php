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
use Pimcore\Bundle\StudioBackendBundle\Perspective\Repository\PerspectiveConfigRepository;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\Perspectives;
use Pimcore\Bundle\StudioBackendBundle\Util\Config\ConfigKeyMapperInterface;
use Pimcore\Config\LocationAwareConfigRepository;
use ReflectionProperty;
use function array_column;

/**
 * @internal
 */
final class PerspectiveConfigRepositoryTest extends Unit
{
    private const ID = 'pme_perspective';

    private const FILE = LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG;

    private const STORE = LocationAwareConfigRepository::LOCATION_SETTINGS_STORE;

    private const DISABLED = LocationAwareConfigRepository::LOCATION_DISABLED;

    /**
     * @dataProvider readOnlyProvider
     *
     * @throws Exception
     */
    public function testSaveIsRefusedForReadOnlyConfiguration(string $id, string $writeTarget, ?string $source): void
    {
        $storage = $this->createStorage($writeTarget, $source);
        $storage->expects($this->never())->method('saveConfig');

        $this->expectException(NotWriteableException::class);

        $this->createRepository($storage)->saveConfiguration($id, ['name' => 'changed']);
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

        $this->createRepository($storage)->deleteConfiguration($id);
    }

    public static function readOnlyProvider(): array
    {
        return [
            'defined in a config file' => [self::ID, self::STORE, self::FILE],
            'write target disabled, existing' => [self::ID, self::DISABLED, self::STORE],
            'write target disabled, new' => [self::ID, self::DISABLED, null],
            'built-in default' => [Perspectives::DEFAULT_ID->value, self::STORE, null],
            'built-in default with a stored entry' => [Perspectives::DEFAULT_ID->value, self::STORE, self::STORE],
        ];
    }

    /**
     * @throws Exception
     */
    public function testNewAndStoredConfigurationsAreSaved(): void
    {
        foreach ([null, self::STORE] as $source) {
            $storage = $this->createStorage(self::STORE, $source);
            $storage->expects($this->once())->method('saveConfig')->with(self::ID, ['name' => 'changed']);

            $this->createRepository($storage)->saveConfiguration(self::ID, ['name' => 'changed']);
        }
    }

    /**
     * @throws Exception
     */
    public function testStoredConfigurationIsDeletedFromItsDataSource(): void
    {
        $storage = $this->createStorage(self::STORE, self::STORE);
        $storage->expects($this->once())->method('deleteData')->with(self::ID, self::STORE);

        $this->createRepository($storage)->deleteConfiguration(self::ID);
    }

    /**
     * @throws Exception
     */
    public function testDeletingUnknownConfigurationIsNotFound(): void
    {
        $storage = $this->createStorage(self::STORE, null);
        $storage->expects($this->never())->method('deleteData');

        $this->expectException(NotFoundException::class);

        $this->createRepository($storage)->deleteConfiguration(self::ID);
    }

    /**
     * An entry stored under the built-in ID would show up as a second default perspective.
     *
     * @throws Exception
     */
    public function testListSkipsStoredEntryOfBuiltInId(): void
    {
        $storage = $this->createStorage(self::STORE, self::STORE);
        $storage->method('fetchAllKeys')->willReturn([Perspectives::DEFAULT_ID->value, self::ID]);

        $configurations = $this->createRepository($storage)->listConfigurations();

        $this->assertSame([self::ID], array_column($configurations, 'id'));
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
    private function createRepository(LocationAwareConfigRepository $storage): PerspectiveConfigRepository
    {
        $keyMapper = $this->makeEmpty(ConfigKeyMapperInterface::class, [
            'mapKeysForApp' => static fn (array $data): array => $data,
            'mapKeysForConfig' => static fn (array $data): array => $data,
        ]);
        $default = [Perspectives::DEFAULT_ID->value => ['id' => Perspectives::DEFAULT_ID->value]];
        $repository = new PerspectiveConfigRepository($keyMapper, [], [], $default);
        (new ReflectionProperty($repository, 'repository'))->setValue($repository, $storage);

        return $repository;
    }
}
