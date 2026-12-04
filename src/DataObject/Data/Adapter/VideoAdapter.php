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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter;

use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\AssetPreviewDataTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\TargetIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Video as VideoAsset;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Video as VideoData;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\Video;
use Pimcore\Model\UserInterface;
use Pimcore\Normalizer\NormalizerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function in_array;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class VideoAdapter implements SetterDataInterface, DataNormalizerInterface, SearchPreviewDataInterface
{
    use AssetPreviewDataTrait;
    use ElementProviderTrait;
    use TargetIdTrait;

    public function __construct(
        private AssetResolverInterface $assetResolver,
        private DataServiceInterface $dataService,
        private ElementDataServiceInterface $elementDataService,
        private TargetRefusalServiceInterface $targetRefusalService
    ) {
    }

    public function getDataForSetter(
        Concrete $element,
        Data $fieldDefinition,
        string $key,
        array $data,
        UserInterface $user,
        ?FieldContextData $contextData = null,
        bool $isPatch = false
    ): ?Video {
        $adapterData = $data[$key] ?? null;
        if (!is_array($adapterData)) {
            if (!empty($adapterData)) {
                $this->targetRefusalService->refuse($key, $adapterData);
            }

            return null;
        }

        if (($adapterData['type'] ?? null) === ElementTypes::TYPE_ASSET && !empty($adapterData['data'])) {
            $adapterData['data'] = $this->resolveAsset($key, $adapterData['data']);
            $adapterData['poster'] = $this->resolveAsset($key, $adapterData['poster'] ?? null);
        }

        // Mirror Video::getDataFromEditmode(): without an actual video there is no value, so that a
        // mandatory video field is still reported as empty after confirming the settings dialog.
        if (empty($adapterData['data'])) {
            return null;
        }

        if (
            $fieldDefinition instanceof VideoData
            && !in_array($adapterData['type'] ?? null, $fieldDefinition->getSupportedTypes(), true)
        ) {
            $this->targetRefusalService->refuse($key, $data[$key]);

            return null;
        }

        return $this->createVideoObject($adapterData);
    }

    public function getPreviewFieldData(
        mixed $value,
        Data $fieldDefinition,
        array $data
    ): array {
        if (!$fieldDefinition instanceof VideoData || !$value instanceof VideoAsset) {
            return $data;
        }

        // The thumbnail path contains the asset folder path, so it is only built for viewable assets.
        if (!$this->hasViewAccess($value)) {
            return $data;
        }

        $key = $this->dataService->getPreviewFieldName($fieldDefinition);
        $data[$key] = $this->getSearchPreviewThumbnailPath($value);

        return $data;
    }

    private function createVideoObject(array $adapterData): Video
    {
        $video = new Video();
        $video->setData($adapterData['data']);
        $video->setType($adapterData['type']);
        $video->setPoster($adapterData['poster'] ?? null);
        $video->setTitle($adapterData['title'] ?? null);
        $video->setDescription($adapterData['description'] ?? null);

        return $video;
    }

    private function resolveAsset(string $key, mixed $assetData): ?Asset
    {
        if ($this->namesNoTarget($assetData)) {
            return null;
        }

        $id = is_array($assetData) ? $this->toTargetId($assetData['id']) : null;
        $asset = $id === null ? null : $this->assetResolver->getById($id);
        if ($asset === null) {
            $this->targetRefusalService->refuse($key, $assetData);
        }

        return $asset;
    }

    public function normalize(mixed $value, Data $fieldDefinition): mixed
    {

        if (!$value instanceof Video || !$fieldDefinition instanceof NormalizerInterface) {
            return null;
        }

        $data = $fieldDefinition->normalize($value);

        // Poster and video asset can be any asset id, so their path and subtype are only handed out
        // to a user who is allowed to view them.
        if (isset($data['poster'])) {
            $poster = $value->getPoster();
            $hasViewAccess = $poster instanceof Asset && $this->hasViewAccess($poster);
            $data['poster']['fullPath'] = $hasViewAccess ? $poster->getRealFullPath() : '';
            $data['poster']['hasViewAccess'] = $hasViewAccess;
        }

        $type = $data['type'] ?? '';
        if (isset($data['data']) && $type === ElementTypes::TYPE_ASSET) {
            $asset = $value->getData();
            $hasViewAccess = $asset instanceof Asset && $this->hasViewAccess($asset);
            $data['data']['fullPath'] = $hasViewAccess ? $asset->getRealFullPath() : '';
            $data['data']['subtype'] = $hasViewAccess ? $asset->getType() : '';
            $data['data']['hasViewAccess'] = $hasViewAccess;
        }

        return $data;
    }

    private function hasViewAccess(Asset $asset): bool
    {
        return $this->elementDataService->getRelatedElementData($asset)->getHasViewAccess();
    }
}
