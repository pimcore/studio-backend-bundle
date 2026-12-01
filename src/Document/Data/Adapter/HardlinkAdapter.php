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

namespace Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter;

use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Model\SettingsDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SettingsNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\Settings\HardlinkSettingsData;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\AdapterLoader;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_key_exists;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(AdapterLoader::DOCUMENT_TYPE_ADAPTER_TAG->value)]
final readonly class HardlinkAdapter implements SetterDataInterface, SettingsNormalizerInterface
{
    private const string SOURCE_PATH_KEY = 'sourcePath';

    private const string SOURCE_ID_KEY = 'sourceId';

    private const array ALLOWED_SETTINGS_KEYS = [
        'propertiesFromSource',
        'childrenFromSource',
    ];

    public function __construct(
        private DocumentResolverInterface $documentResolver,
        private SecurityServiceInterface $securityService
    ) {
    }

    /**
     * @throws ForbiddenException
     */
    public function setData(Document $document, array $data, UserInterface $user): void
    {
        if (!$document instanceof Hardlink) {
            return;
        }

        if (!isset($data[DocumentFieldKeys::SETTINGS_DATA->value])) {
            return;
        }

        $this->securityService->hasElementPermission($document, $user, ElementPermissions::SETTINGS_PERMISSION);
        $settingsData = $data[DocumentFieldKeys::SETTINGS_DATA->value];
        if (!is_array($settingsData)) {
            return;
        }

        if (
            array_key_exists(self::SOURCE_PATH_KEY, $settingsData) ||
            array_key_exists(self::SOURCE_ID_KEY, $settingsData)
        ) {
            $this->setSource($document, $settingsData, $user);
        }

        $document->setValues(array_intersect_key($settingsData, array_flip(self::ALLOWED_SETTINGS_KEYS)));
    }

    public function normalizeSettings(Document $document): ?SettingsDataInterface
    {
        if (!$document instanceof Hardlink) {
            return null;
        }

        return new HardlinkSettingsData(
            sourceId: $document->getSourceId(),
            propertiesFromSource: $document->getPropertiesFromSource(),
            childrenFromSource: $document->getChildrenFromSource(),
            sourcePath: $document->getSourceDocument()?->getRealFullPath()
        );
    }

    /**
     * @throws ForbiddenException
     */
    private function setSource(Hardlink $document, array $settingsData, UserInterface $user): void
    {
        $source = null;
        if (isset($settingsData[self::SOURCE_PATH_KEY])) {
            $source = $this->documentResolver->getByPath((string) $settingsData[self::SOURCE_PATH_KEY]);
        } elseif (isset($settingsData[self::SOURCE_ID_KEY]) && is_numeric($settingsData[self::SOURCE_ID_KEY])) {
            $source = $this->documentResolver->getById((int) $settingsData[self::SOURCE_ID_KEY]);
        }

        if (!$source instanceof Document) {
            $document->setSourceId(null);

            return;
        }

        if ($source->getId() !== $document->getSourceId()) {
            $this->securityService->hasElementPermission($source, $user, ElementPermissions::VIEW_PERMISSION);
        }

        $document->setSourceId($source->getId());
    }
}
