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

namespace Pimcore\Bundle\StudioBackendBundle\Setting\Provider;

use Pimcore\Bundle\StaticResolverBundle\Lib\ConfigResolver;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\VersionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\AdminLanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\SystemSettingsConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function ini_get;

/**
 * @internal
 */
#[AutoconfigureTag('pimcore.studio_backend.settings_provider')]
final readonly class SystemSettingsProvider implements SettingsProviderInterface, UpdateSettingsProviderInterface
{
    use ElementProviderTrait;

    private array $systemSettings;

    public function __construct(
        SystemSettingsConfig $systemSettingsConfig,
        private ToolResolverInterface $toolResolver,
        private VersionResolverInterface $versionResolver,
        private ConfigResolver $configResolver,
        private ServiceResolverInterface $serviceResolver,
        private ElementDataServiceInterface $elementDataService,
        private AdminLanguageServiceInterface $adminLanguageService,
        private bool $autoCreateTranslations = true,
    ) {
        $this->systemSettings = $systemSettingsConfig->getSystemSettingsConfig();
    }

    public function getSettings(): array
    {
        return [
            'requiredLanguages' => $this->systemSettings['general']['required_languages'] ??
                $this->systemSettings['general']['valid_languages'],
            'validLanguages' => $this->systemSettings['general']['valid_languages'],
            'fallbackLanguages' => $this->systemSettings['general']['fallback_languages'],
            'defaultLanguage' => $this->systemSettings['general']['default_language'] ?? '',
            'language' => $this->systemSettings['general']['language'] ?? '',
            'documents' => $this->getDocumentSettings(),
            'objects' => $this->systemSettings['objects'] ?? [],
            'assets' => $this->systemSettings['assets'] ?? [],
            'errorPages' => $this->systemSettings['error_pages'] ?? [],
            'redirectToMainDomain' => $this->systemSettings['redirect_to_maindomain'] ?? false,
            'email' => $this->systemSettings['email'] ?? [],
            'availableAdminLanguages' => $this->adminLanguageService->getAvailableAdminLanguages(),
            'validLocales' => $this->toolResolver->getSupportedJSLocales(),
            'debug_admin_translations' => (bool)$this->systemSettings['general']['debug_admin_translations'],
            'auto_create_translations' => $this->autoCreateTranslations,
            'main_domain' => $this->systemSettings['general']['domain'],
            'upload_max_filesize' => $this->getUploadMaxFilesize(),
            'session_gc_maxlifetime' => $this->getSessionLifeTime(),
            'platform_version' => $this->versionResolver->getPlatformVersion(),
            'version' => $this->versionResolver->getVersion(),
            'environment' => $this->configResolver->getEnvironment(),
            'isWriteable' => (bool)($this->systemSettings['writeable'] ?? false),
        ];
    }

    public function prepareSettingsForUpdate(array $data): array
    {
        $preparedData = [];
        $languages = $data['general']['valid_languages'] ?? [];

        foreach ($languages as $language) {
            $preparedData['general.fallbackLanguages.' . $language] =
                implode(',', $data['general']['fallback_languages'][$language] ?? []);

            $preparedData['documents.error_pages.localized.' . $language] =
                $data['documents']['error_pages']['localized'][$language]['fullPath'] ?? '';
        }

        $preparedData['objects.versions.days'] = $data['objects']['versions']['days'];
        $preparedData['objects.versions.steps'] = $data['objects']['versions']['steps'];
        $preparedData['assets.versions.days'] = $data['assets']['versions']['days'];
        $preparedData['assets.versions.steps'] = $data['assets']['versions']['steps'];
        $preparedData['documents.versions.days'] = $data['documents']['versions']['days'];
        $preparedData['documents.versions.steps'] = $data['documents']['versions']['steps'];
        $preparedData['documents.error_pages.default'] = $data['documents']['error_pages']['default']['fullPath'] ?? '';
        $preparedData['general.validLanguages'] = implode(',', $languages);
        $preparedData['general.fallbackLanguages'] = $data['general']['fallback_languages'];
        $preparedData['general.requiredLanguages'] = implode(',', $data['general']['required_languages']);
        $preparedData['general.domain'] = $data['general']['domain'];
        $preparedData['general.redirect_to_maindomain'] = $data['general']['redirect_to_maindomain'];
        $preparedData['general.defaultLanguage'] = $data['general']['default_language'];
        $preparedData['general.debug_admin_translations'] = $data['general']['debug_admin_translations'];
        $preparedData['email.debug.emailAddresses'] = implode(',', $data['email']['debug']['email_addresses'] ?? []);

        return $preparedData;
    }

    private function getSessionLifeTime(): int
    {
        $lifetime = ini_get('session.gc_maxlifetime');
        if (empty($lifetime)) {
            $lifetime = 120;
        }

        return (int)$lifetime;
    }

    private function getUploadMaxFilesize(): int
    {
        $maxUpload = filesize2bytes(ini_get('upload_max_filesize') . 'B');
        $maxPost = filesize2bytes(ini_get('post_max_size') . 'B');
        $uploadMb = min($maxUpload, $maxPost) ?: $maxUpload;

        return (int)$uploadMb;
    }

    private function getDocumentSettings(): array
    {
        $documents = $this->systemSettings['documents'] ?? [];
        if (empty($documents)) {
            return [];
        }

        $errorPages = $documents['error_pages'] ?? [];

        $errorPage = $this->getErrorDocument($errorPages['default'] ?? null);
        if ($errorPage) {
            $errorPages['default'] = $this->elementDataService->getRelatedElementData(
                $errorPage
            );
        }

        foreach ($errorPages['localized'] ?? [] as $language => $localizedErrorPage) {
            $element = $this->getErrorDocument($localizedErrorPage);
            if (!$element) {
                continue;
            }
            $errorPages['localized'][$language] = $this->elementDataService->getRelatedElementData(
                $element
            );
        }

        $documents['error_pages'] = $errorPages;

        return $documents;
    }

    private function getErrorDocument(?string $path): ?ElementInterface
    {
        if (!$path) {
            return null;
        }

        return $this->getElementByPath(
            $this->serviceResolver,
            'document',
            $path
        );
    }
}
