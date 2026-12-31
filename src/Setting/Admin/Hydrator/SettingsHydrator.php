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

namespace Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Hydrator;

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Assets;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Branding;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Settings;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\UpdateSettings;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Asset\Image;

/**
 * @internal
 */
final readonly class SettingsHydrator implements SettingsHydratorInterface
{
    use ElementProviderTrait;

    public function __construct(
        private ElementDataServiceInterface $elementDataService,
        private ServiceResolverInterface $serviceResolver
    ) {
    }

    public function hydrate(array $data): Settings
    {
        $branding = new Branding(
            $data['branding']['background_shade'] ?? '',
            $data['branding']['brand_color'] ?? '',
            $this->getRelatedElementData(
                $data['branding']['login_screen_custom_background_image'] ?? null
            ),
            $this->getRelatedElementData(
                $data['branding']['custom_logo'] ?? null
            )
        );

        $assets = new Assets(
            $data['assets']['hide_edit_image'] ?? false,
            $data['assets']['disable_tree_preview'] ?? false,
        );

        return new Settings(
            $branding,
            $assets,
            $data['isWriteable'] ?? false,
        );
    }

    /**
     * @throws NotFoundException|InvalidElementTypeException
     */
    public function dehydrate(UpdateSettings $adminSettings): array
    {
        $branding = $adminSettings->getBranding();
        $assets = $adminSettings->getAssets();

        return [
            'branding' => [
                'background_shade' => $branding->getBackgroundShade(),
                'brand_color' => $branding->getBrandColor(),
                'custom_logo' => $this->getRelatedElementDataAsArray(
                    $branding->getCustomLogo()
                ),
                'login_screen_custom_background_image' => $this->getRelatedElementDataAsArray(
                    $branding->getLoginScreenCustomBackgroundImage()
                ),
            ],
            'assets' => [
                'hide_edit_image' => $assets->getHideEditImage(),
                'disable_tree_preview' => $assets->getDisableTreePreview(),
            ],
        ];
    }

    private function getRelatedElementDataAsArray(?RelatedElementData $relatedElementData): ?array
    {
        if ($relatedElementData === null) {
            return null;
        }

        $this->assertImageAsset($relatedElementData);

        return [
            'type' => $relatedElementData->getType(),
            'id' => $relatedElementData->getId(),
        ];
    }

    /**
     * The branding images are shown on the public login screen: they have to be existing image assets.
     *
     * @throws NotFoundException|InvalidElementTypeException
     */
    private function assertImageAsset(RelatedElementData $relatedElementData): void
    {
        if ($relatedElementData->getType() !== ElementTypes::TYPE_ASSET) {
            throw new InvalidElementTypeException($relatedElementData->getType());
        }

        $asset = $this->getElement($this->serviceResolver, ElementTypes::TYPE_ASSET, $relatedElementData->getId());
        if (!$asset instanceof Image) {
            throw new InvalidElementTypeException($asset->getType(), ElementTypes::TYPE_ASSET);
        }
    }

    /**
     * A reference to an element that does not exist any more (deleted asset) is treated as not set,
     * so that the settings and the login screen keep working.
     */
    private function getRelatedElementData(?array $elementData): ?RelatedElementData
    {
        if ($elementData === null || !isset($elementData['type'], $elementData['id'])) {
            return null;
        }

        try {
            $element = $this->getElement(
                $this->serviceResolver,
                $elementData['type'],
                $elementData['id']
            );
        } catch (NotFoundException) {
            return null;
        }

        return $this->elementDataService->getRelatedElementData($element);
    }
}
