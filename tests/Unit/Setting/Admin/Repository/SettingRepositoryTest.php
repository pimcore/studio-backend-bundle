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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Setting\Admin\Repository;

use ArrayObject;
use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingRepository;
use Pimcore;
use Pimcore\Config\LocationAwareConfigRepository;
use ReflectionProperty;
use Symfony\Component\HttpKernel\KernelInterface;
use function sys_get_temp_dir;
use function uniqid;

final class SettingRepositoryTest extends Unit
{
    private ?KernelInterface $kernelBefore = null;

    private bool $kernelStubbed = false;

    protected function _after(): void
    {
        if ($this->kernelStubbed) {
            // Pimcore::setKernel() does not take null, so the previous kernel goes back by reflection.
            (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(null, $this->kernelBefore);
            $this->kernelStubbed = false;
        }
    }

    private function stubKernel(bool $debug): void
    {
        if (!$this->kernelStubbed) {
            $this->kernelBefore = Pimcore::getKernel();
            $this->kernelStubbed = true;
        }
        Pimcore::setKernel($this->makeEmpty(KernelInterface::class, ['isDebug' => $debug]));
    }

    /**
     * The real repository reading the symfony configuration only, with saveConfig() recording
     * into `$saved` instead of writing, so no settings store or yaml file is touched.
     *
     * @param ArrayObject<int, array{string, mixed}> $saved
     * @param array<string, mixed> $containerConfig
     */
    private function store(
        ArrayObject $saved,
        string $writeTarget,
        array $containerConfig = []
    ): LocationAwareConfigRepository {
        return new class($saved, $containerConfig, $writeTarget) extends LocationAwareConfigRepository {
            /**
             * @param ArrayObject<int, array{string, mixed}> $saved
             * @param array<string, mixed> $containerConfig
             */
            public function __construct(private readonly ArrayObject $saved, array $containerConfig, string $writeTarget)
            {
                parent::__construct($containerConfig, SettingRepository::SCOPE, [
                    self::READ_TARGET => [self::TYPE => self::LOCATION_SYMFONY_CONFIG],
                    self::WRITE_TARGET => [
                        self::TYPE => $writeTarget,
                        // a directory without a yaml file in it
                        self::OPTIONS => [self::DIRECTORY => sys_get_temp_dir() . '/' . uniqid('settings-', true)],
                    ],
                ]);
            }

            public function saveConfig(string $key, mixed $data, ?callable $yamlStructureCallback = null): void
            {
                $this->saved->append([$key, $data]);
            }
        };
    }

    public function testSaveIsRefusedWhenTheWriteTargetIsDisabled(): void
    {
        $saved = new ArrayObject();
        $store = $this->store(
            $saved,
            LocationAwareConfigRepository::LOCATION_DISABLED,
            [Configuration::ADMIN_SETTINGS_NODE => ['branding' => ['colorAdminInterface' => '#000000']]]
        );
        $repository = new SettingRepository([], [], $store);

        $this->assertFalse($repository->getConfiguration()['isWriteable']);

        try {
            $repository->saveConfiguration(['branding' => ['colorAdminInterface' => '#ffffff']]);
            $this->fail('Saving not writeable admin settings must be refused.');
        } catch (NotWriteableException) {
        }

        $this->assertSame([], $saved->getArrayCopy());
    }

    public function testSaveIsRefusedWithoutStoredSettingsWhenTheWriteTargetIsDisabled(): void
    {
        $store = $this->store(new ArrayObject(), LocationAwareConfigRepository::LOCATION_DISABLED);

        $this->expectException(NotWriteableException::class);

        (new SettingRepository([], [], $store))->saveConfiguration(['branding' => []]);
    }

    public function testSaveIsRefusedWhenTheWriteTargetIsInvalid(): void
    {
        $store = $this->store(new ArrayObject(), 'vendor.unknown-target');

        $this->expectException(NotWriteableException::class);
        $this->expectExceptionMessage('Could not save the admin settings configuration: Invalid write location: vendor.unknown-target');

        (new SettingRepository([], [], $store))->saveConfiguration(['branding' => []]);
    }

    public function testSaveIsWrittenWhenTheSettingsAreWriteable(): void
    {
        $saved = new ArrayObject();
        $store = $this->store($saved, LocationAwareConfigRepository::LOCATION_SETTINGS_STORE);
        $repository = new SettingRepository([], [], $store);
        $values = ['branding' => ['colorAdminInterface' => '#ffffff']];

        $this->assertTrue($repository->getConfiguration()['isWriteable']);

        $repository->saveConfiguration($values);

        $this->assertSame([[Configuration::ADMIN_SETTINGS_NODE, $values]], $saved->getArrayCopy());
    }

    public function testSaveIsRefusedForTheSymfonyConfigOutsideDebug(): void
    {
        $this->stubKernel(false);
        $saved = new ArrayObject();
        $repository = new SettingRepository(
            [],
            [],
            $this->store($saved, LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG)
        );

        $this->assertFalse($repository->getConfiguration()['isWriteable']);

        try {
            $repository->saveConfiguration(['branding' => ['colorAdminInterface' => '#ffffff']]);
            $this->fail('Saving the admin settings to the symfony configuration outside debug must be refused.');
        } catch (NotWriteableException) {
        }

        $this->assertSame([], $saved->getArrayCopy());
    }

    public function testSaveIsWrittenToTheSymfonyConfigInDebug(): void
    {
        $this->stubKernel(true);
        $saved = new ArrayObject();
        $repository = new SettingRepository(
            [],
            [],
            $this->store($saved, LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG)
        );
        $values = ['branding' => ['colorAdminInterface' => '#ffffff']];

        $repository->saveConfiguration($values);

        $this->assertSame([[Configuration::ADMIN_SETTINGS_NODE, $values]], $saved->getArrayCopy());
    }

    public function testSaveIsRefusedWhenTheSettingsComeFromAnotherSourceThanTheWriteTarget(): void
    {
        $saved = new ArrayObject();
        $repository = new SettingRepository([], [], $this->store(
            $saved,
            LocationAwareConfigRepository::LOCATION_SETTINGS_STORE,
            [Configuration::ADMIN_SETTINGS_NODE => ['branding' => ['colorAdminInterface' => '#000000']]]
        ));

        $this->assertFalse($repository->getConfiguration()['isWriteable']);

        try {
            $repository->saveConfiguration(['branding' => ['colorAdminInterface' => '#ffffff']]);
            $this->fail('Saving admin settings read from the symfony configuration into the settings store must be refused.');
        } catch (NotWriteableException) {
        }

        $this->assertSame([], $saved->getArrayCopy());
    }
}
