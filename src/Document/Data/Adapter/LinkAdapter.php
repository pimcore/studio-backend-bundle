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

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Model\SettingsDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SettingsNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\Settings\LinkSettingsData;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\AdapterLoader;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_key_exists;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(AdapterLoader::DOCUMENT_TYPE_ADAPTER_TAG->value)]
final readonly class LinkAdapter implements SetterDataInterface, SettingsNormalizerInterface
{
    private const string PATH_KEY = 'path';

    private const string LINK_TYPE_KEY = 'linkType';

    private const string INTERNAL_TYPE_KEY = 'internalType';

    private const string INTERNAL_KEY = 'internal';

    private const string DIRECT_KEY = 'direct';

    private const array ALLOWED_SETTINGS_KEYS = [
        self::LINK_TYPE_KEY,
        self::INTERNAL_TYPE_KEY,
        self::INTERNAL_KEY,
        self::DIRECT_KEY,
    ];

    public function __construct(
        private ServiceResolverInterface $elementService,
        private SecurityServiceInterface $securityService,
    ) {
    }

    /**
     * @throws ForbiddenException
     */
    public function setData(Document $document, array $data, UserInterface $user): void
    {
        if (!$document instanceof Link) {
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

        $settings = $this->setLinkData($document, $settingsData, $user);

        $document->setValues(array_intersect_key($settings, array_flip(self::ALLOWED_SETTINGS_KEYS)));
    }

    public function normalizeSettings(Document $document): ?SettingsDataInterface
    {
        if (!$document instanceof Link) {
            return null;
        }

        return new LinkSettingsData(
            $document->getInternal(),
            $document->getInternalType(),
            $document->getDirect(),
            $document->getLinktype(),
            $document->getHref(),
            $document->getRawHref(),
        );
    }

    /**
     * @throws ForbiddenException
     */
    private function setLinkData(Link $document, array $settingsData, UserInterface $user): array
    {
        // Only `path` sets the target: without it, none of the target fields is applied.
        if (!array_key_exists(self::PATH_KEY, $settingsData)) {
            return [];
        }

        // The internal target id is only ever taken from a resolved element, never from the client.
        unset($settingsData[self::INTERNAL_KEY]);

        $path = $settingsData[self::PATH_KEY];

        if ($path === null || $path === '') {
            return $this->clearLinkData($settingsData);
        }

        $internalTypeSet = $this->isInternalTypeKeySet($settingsData);
        if (($settingsData[self::LINK_TYPE_KEY] ?? null) === self::INTERNAL_KEY && $internalTypeSet) {
            $internalType = $settingsData[self::INTERNAL_TYPE_KEY];
            $target = $this->elementService->getElementByPath($internalType, $path);
            if ($target instanceof ElementInterface) {
                $this->checkTargetPermission($document, $target, $internalType, $user);
                $settingsData[self::INTERNAL_KEY] = $target->getId();
                $settingsData[self::DIRECT_KEY] = '';

                return $settingsData;
            }
        }

        if ($internalTypeSet) {

            return $this->setDirectLinkData($settingsData, $path);
        }

        return $this->setLinkByPath($document, $settingsData, $path, $user);
    }

    /**
     * @throws ForbiddenException
     */
    private function setLinkByPath(Link $document, array $settingsData, string $path, UserInterface $user): array
    {
        foreach ([ElementTypes::TYPE_OBJECT, ElementTypes::TYPE_DOCUMENT, ElementTypes::TYPE_ASSET] as $type) {
            $target = $this->elementService->getElementByPath($type, $path);
            if ($target instanceof ElementInterface) {
                $this->checkTargetPermission($document, $target, $type, $user);
                $settingsData[self::LINK_TYPE_KEY] = self::INTERNAL_KEY;
                $settingsData[self::INTERNAL_TYPE_KEY] = $type;
                $settingsData[self::INTERNAL_KEY] = $target->getId();
                $settingsData[self::DIRECT_KEY] = '';

                return $settingsData;
            }
        }

        return $this->setDirectLinkData($settingsData, $path);
    }

    /**
     * Requires the view permission on the target unless it is the link's current internal target.
     *
     * @throws ForbiddenException
     */
    private function checkTargetPermission(
        Link $document,
        ElementInterface $target,
        string $type,
        UserInterface $user
    ): void {
        if (
            $document->getLinktype() === self::INTERNAL_KEY &&
            $document->getInternalType() === $type &&
            (int) $document->getInternal() === $target->getId()
        ) {
            return;
        }

        $this->securityService->hasElementPermission($target, $user, ElementPermissions::VIEW_PERMISSION);
    }

    private function setDirectLinkData(array $settingsData, string $path): array
    {
        $settingsData[self::LINK_TYPE_KEY] = self::DIRECT_KEY;
        $settingsData[self::INTERNAL_TYPE_KEY] = null;
        $settingsData[self::INTERNAL_KEY] = null;
        $settingsData[self::DIRECT_KEY] = $path;

        return $settingsData;
    }

    private function isInternalTypeKeySet(array $settingsData): bool
    {
        return isset($settingsData[self::INTERNAL_TYPE_KEY]) &&
        $settingsData[self::INTERNAL_TYPE_KEY] !== '';
    }

    private function clearLinkData(array $settingsData): array
    {
        $settingsData[self::LINK_TYPE_KEY] = self::INTERNAL_KEY;
        $settingsData[self::DIRECT_KEY] = '';
        $settingsData[self::INTERNAL_TYPE_KEY] = null;
        $settingsData[self::INTERNAL_KEY] = null;

        return $settingsData;
    }
}
