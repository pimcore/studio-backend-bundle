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

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Hydrator\SettingsHydrator;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingRepository;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingsStoreCopyProvider;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Assets;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Branding;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\UpdateSettings;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Symfony\Component\Config\Definition\Processor;
use function interface_exists;
use function is_array;
use function ksort;

/**
 * `pimcore:config:copy-to-settings-store` has to store the appearance and branding settings in
 * the shape a save from Studio produces, so that Studio reads them unchanged once the read
 * target is the settings store.
 *
 * @internal
 */
final class SettingsStoreCopyProviderTest extends Unit
{
    protected function _before(): void
    {
        if (!interface_exists(ConfigProviderInterface::class)) {
            $this->markTestSkipped('The installed pimcore/pimcore has no settings store copy command yet.');
        }
    }

    public function testValuesHaveTheShapeOfASaveFromStudio(): void
    {
        $provider = new SettingsStoreCopyProvider($this->adminSettings([
            'branding' => ['background_shade' => '#CCCCCC', 'brand_color' => '#FFCC00'],
            'assets' => ['hide_edit_image' => true],
        ]));

        $this->assertSameSettings(
            $this->savedFromStudio(new UpdateSettings(
                new Branding('#CCCCCC', '#FFCC00'),
                new Assets(true, false)
            )),
            $provider->getValues()
        );
    }

    public function testValuesWithLogoAndBackgroundImageHaveTheShapeOfASaveFromStudio(): void
    {
        $provider = new SettingsStoreCopyProvider($this->adminSettings([
            'branding' => [
                'background_shade' => '#CCCCCC',
                'brand_color' => '#FFCC00',
                'login_screen_custom_background_image' => ['id' => 7, 'type' => 'asset'],
                'custom_logo' => ['id' => '12', 'type' => 'asset'],
            ],
        ]));

        $this->assertSameSettings(
            $this->savedFromStudio(new UpdateSettings(
                new Branding(
                    '#CCCCCC',
                    '#FFCC00',
                    new RelatedElementData(7, 'asset', 'image', '/background.jpg'),
                    new RelatedElementData(12, 'asset', 'image', '/logo.svg')
                ),
                new Assets(false, false)
            )),
            $provider->getValues()
        );
    }

    public function testDefaultsHaveTheShapeOfASaveFromStudio(): void
    {
        $provider = new SettingsStoreCopyProvider($this->adminSettings([]));

        $this->assertSameSettings(
            $this->savedFromStudio(new UpdateSettings(new Branding('', ''), new Assets(false, false))),
            $provider->getValues()
        );
    }

    public function testEntryIsTheOneTheSettingsAreReadFrom(): void
    {
        $provider = new SettingsStoreCopyProvider($this->adminSettings([]));

        $this->assertSame(SettingRepository::SCOPE, $provider->getSettingsStoreScope());
        $this->assertSame(Configuration::ADMIN_SETTINGS_NODE, $provider->getSettingsStoreId());
        $this->assertSame(
            'pimcore_studio_backend.config_location.admin_settings',
            $provider->getConfigLocationPath()
        );
    }

    /**
     * The order of the keys does not matter for the stored JSON, their values and types do.
     */
    private function assertSameSettings(array $expected, array $actual): void
    {
        $this->assertSame($this->sortKeys($expected), $this->sortKeys($actual));
    }

    private function sortKeys(array $values): array
    {
        ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->sortKeys($value);
            }
        }

        return $values;
    }

    /**
     * The admin settings as the container holds them, after processing the configuration.
     */
    private function adminSettings(array $configured): array
    {
        return (new Processor())->processConfiguration(
            new Configuration(),
            [[Configuration::ADMIN_SETTINGS_NODE => $configured]]
        )[Configuration::ADMIN_SETTINGS_NODE];
    }

    private function savedFromStudio(UpdateSettings $settings): array
    {
        $hydrator = new SettingsHydrator(
            $this->makeEmpty(ElementDataServiceInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class)
        );

        return $hydrator->dehydrate($settings);
    }
}
