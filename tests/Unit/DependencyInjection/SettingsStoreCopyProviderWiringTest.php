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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\PimcoreStudioBackendExtension;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingsStoreCopyProvider;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use ReflectionMethod;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use function dirname;
use function interface_exists;

/**
 * The admin settings join pimcore:config:copy-to-settings-store when the installed pimcore/pimcore has
 * that command, and the bundle keeps working with a pimcore/pimcore that does not. Each case runs on
 * the core version it is about: CI runs the lowest and the highest dependencies.
 *
 * @internal
 */
final class SettingsStoreCopyProviderWiringTest extends Unit
{
    private const array ADMIN_SETTINGS = [
        'branding' => ['background_shade' => '#CCCCCC', 'brand_color' => '#FFCC00'],
        'assets' => ['hide_edit_image' => false, 'disable_tree_preview' => true],
    ];

    public function testProviderGetsTheAdminSettings(): void
    {
        if (!interface_exists(ConfigProviderInterface::class)) {
            $this->markTestSkipped('The installed pimcore/pimcore has no settings store copy command.');
        }

        $container = $this->buildContainer();

        $definition = $container->getDefinition(SettingsStoreCopyProvider::class);
        $this->assertSame(self::ADMIN_SETTINGS, $definition->getArgument('$adminSettings'));
        $this->assertTrue($definition->isAutoconfigured());
    }

    public function testProviderIsRemovedWithoutTheCommand(): void
    {
        if (interface_exists(ConfigProviderInterface::class)) {
            $this->markTestSkipped('The installed pimcore/pimcore has the settings store copy command.');
        }

        $container = $this->buildContainer();

        $this->assertFalse($container->hasDefinition(SettingsStoreCopyProvider::class));
    }

    /**
     * Loads the real service definition from config/settings_admin.yaml, then invokes the real
     * (private) wiring method against it, as PimcoreStudioBackendExtension::load() does.
     */
    private function buildContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $loader->load('settings_admin.yaml');

        $extension = new PimcoreStudioBackendExtension();
        $method = new ReflectionMethod($extension, 'configureSettingsStoreCopyProvider');
        $method->invoke($extension, [Configuration::ADMIN_SETTINGS_NODE => self::ADMIN_SETTINGS], $container);

        return $container;
    }
}
