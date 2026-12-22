<?php
use Pimcore\Bootstrap;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Pimcore\Model\Exception\NotFoundException;

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    define('PIMCORE_PROJECT_ROOT', __DIR__);
} elseif (file_exists(__DIR__ . '/../../../vendor/autoload.php')) {
    define('PIMCORE_PROJECT_ROOT', __DIR__ . '/../../..');
} elseif (getenv('PIMCORE_PROJECT_ROOT')) {
    define('PIMCORE_PROJECT_ROOT', getenv('PIMCORE_PROJECT_ROOT'));
} else {
    throw new NotFoundException(
        'Unknown configuration! Pimcore project root not found, please set env variable PIMCORE_PROJECT_ROOT.'
    );
}

include_once PIMCORE_PROJECT_ROOT . '/vendor/autoload.php';
Bootstrap::setProjectRoot();
Bootstrap::bootstrap();

if (!defined('PIMCORE_TEST')) {
    define('PIMCORE_TEST', true);
}

// pimcore/pimcore provides this interface for pimcore:config:copy-to-settings-store only after 2026.4. The bundle
// registers its implementation only when the interface exists, so it also runs on an older pimcore/pimcore, as
// installed with the lowest dependencies; declare it for the analysis there. Remove this once composer.json
// requires a pimcore/pimcore that has the interface.
if (!interface_exists(ConfigProviderInterface::class)) {
    require_once __DIR__ . '/phpstan-stubs/ConfigProviderInterface.php';
}
