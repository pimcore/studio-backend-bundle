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

namespace Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository;

use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Pimcore\Config\LocationAwareConfigRepository;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use function is_array;

/**
 * The appearance and branding settings, for `bin/console pimcore:config:copy-to-settings-store`.
 * Only registered when the installed pimcore/pimcore provides the command.
 *
 * Unlike the system settings, the admin settings never lose their YAML file: the bundle loads its
 * directory whatever the targets are, so the container always holds the configured values.
 *
 * @internal
 */
final readonly class SettingsStoreCopyProvider implements ConfigProviderInterface
{
    /**
     * Element references a save from Studio always stores, as null when none is set,
     * while the container leaves them out.
     */
    private const array ELEMENT_REFERENCES = ['custom_logo', 'login_screen_custom_background_image'];

    /**
     * @param array $adminSettings the processed `admin_settings` configuration
     */
    public function __construct(private array $adminSettings)
    {
    }

    public function getName(): string
    {
        return 'Appearance and branding';
    }

    public function getSettingsStoreScope(): string
    {
        return SettingRepository::SCOPE;
    }

    public function getSettingsStoreId(): string
    {
        return Configuration::ADMIN_SETTINGS_NODE;
    }

    public function getConfigLocationPath(): string
    {
        return Configuration::ROOT_NODE . '.' . LocationAwareConfigRepository::CONFIG_LOCATION . '.'
            . Configuration::ADMIN_SETTINGS_NODE;
    }

    /**
     * The settings in the shape a save from Studio stores them (see SettingsHydrator::dehydrate()).
     */
    public function getValues(): array
    {
        $values = $this->adminSettings;
        foreach (self::ELEMENT_REFERENCES as $key) {
            $values['branding'][$key] = $this->getElementReference($values['branding'][$key] ?? null);
        }

        return $values;
    }

    private function getElementReference(mixed $reference): ?array
    {
        if (!is_array($reference) || !isset($reference['type'], $reference['id'])) {
            return null;
        }

        return [
            'type' => (string) $reference['type'],
            'id' => (int) $reference['id'],
        ];
    }
}
