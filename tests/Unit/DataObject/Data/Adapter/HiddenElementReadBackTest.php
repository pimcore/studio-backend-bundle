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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\HotspotImageAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ImageAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\VideoAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\Asset\Video as VideoAsset;
use Pimcore\Model\DataObject\ClassDefinition\Data\Hotspotimage as HotspotImageData;
use Pimcore\Model\DataObject\ClassDefinition\Data\Image as ImageData;
use Pimcore\Model\DataObject\ClassDefinition\Data\Link as LinkData;
use Pimcore\Model\DataObject\ClassDefinition\Data\Video as VideoData;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\Link;
use Pimcore\Model\DataObject\Data\Video;
use Pimcore\Model\Element\Data\MarkerHotspotItem;
use Pimcore\Model\Element\ElementInterface;

/**
 * Read-backs must not disclose the path of elements the user may not view.
 *
 * @internal
 */
final class HiddenElementReadBackTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testHotspotImageIsMaskedWithoutViewAccess(): void
    {
        $image = $this->makeImage(5, '/secret/img.jpg');
        $adapter = $this->makeHotspot([5 => $image], [5 => false]);

        $data = $adapter->normalize([], $this->makeHotspotField())['image'];

        $this->assertSame('', $data['fullPath']);
        $this->assertSame('', $data['subtype']);
        $this->assertFalse($data['hasViewAccess']);
        $this->assertSame(5, $data['id']);
        $this->assertSame('asset', $data['type']);
    }

    /**
     * @throws Exception
     */
    public function testHotspotImageIsKeptWithViewAccess(): void
    {
        $image = $this->makeImage(5, '/pub/img.jpg');
        $adapter = $this->makeHotspot([5 => $image], [5 => true]);

        $data = $adapter->normalize([], $this->makeHotspotField())['image'];

        $this->assertSame('/pub/img.jpg', $data['fullPath']);
        $this->assertSame('image', $data['subtype']);
        $this->assertTrue($data['hasViewAccess']);
    }

    /**
     * @throws Exception
     */
    public function testHotspotLocationItemsAreMaskedIndividually(): void
    {
        $hidden = $this->makeEmpty(Concrete::class, [
            'getId' => 9, 'getType' => 'object', 'isPublished' => true, 'getFullPath' => '/secret/obj',
        ]);
        $visible = $this->makeEmpty(Concrete::class, [
            'getId' => 10, 'getType' => 'object', 'isPublished' => true, 'getFullPath' => '/pub/obj',
        ]);
        $adapter = $this->makeHotspot([9 => $hidden, 10 => $visible], [9 => false, 10 => true]);

        $result = $adapter->normalizeLocationData([
            ['data' => [
                new MarkerHotspotItem(['name' => 'a', 'type' => 'object', 'value' => 9]),
                new MarkerHotspotItem(['name' => 'b', 'type' => 'object', 'value' => 10]),
            ]],
        ]);

        $this->assertSame('', $result[0]['data'][0]['fullPath']);
        $this->assertNull($result[0]['data'][0]['published']);
        $this->assertFalse($result[0]['data'][0]['hasViewAccess']);
        $this->assertSame(9, $result[0]['data'][0]['value']);
        $this->assertSame('/pub/obj', $result[0]['data'][1]['fullPath']);
        $this->assertTrue($result[0]['data'][1]['hasViewAccess']);
    }

    /**
     * @throws Exception
     */
    public function testVideoPosterAndAssetAreMaskedIndependently(): void
    {
        $poster = $this->makeImage(1, '/secret/poster.jpg');
        $asset = $this->makeEmpty(VideoAsset::class, [
            'getId' => 2, 'getType' => 'video', 'getRealFullPath' => '/pub/movie.mp4',
        ]);
        $video = new Video();
        $video->setType('asset');
        $video->setData($asset);
        $video->setPoster($poster);

        $field = $this->makeEmpty(VideoData::class, [
            'normalize' => ['type' => 'asset', 'poster' => ['id' => 1], 'data' => ['id' => 2]],
        ]);
        $adapter = new VideoAdapter(
            $this->makeEmpty(AssetResolverInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeAccess([1 => false, 2 => true]),
            new TargetRefusalService()
        );

        $data = $adapter->normalize($video, $field);

        $this->assertSame('', $data['poster']['fullPath']);
        $this->assertSame('/pub/movie.mp4', $data['data']['fullPath']);
        $this->assertSame('video', $data['data']['subtype']);
    }

    /**
     * @throws Exception
     */
    public function testInternalLinkToHiddenElementHasNoPath(): void
    {
        $target = $this->makeEmpty(Concrete::class, ['getId' => 3, 'getRealFullPath' => '/secret/doc']);
        $link = new Link();
        $link->setInternal(3);
        $link->setInternalType('object');
        $field = $this->makeEmpty(LinkData::class, ['normalize' => ['internal' => 3]]);
        $adapter = new LinkAdapter(
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $target]),
            $this->makeAccess([3 => false])
        );

        $data = $adapter->normalize($link, $field);

        $this->assertEmpty($data['fullPath']);
        $this->assertStringNotContainsString('/secret', (string) json_encode($data));
    }

    /**
     * @throws Exception
     */
    public function testInternalLinkToViewableElementKeepsPath(): void
    {
        $target = $this->makeEmpty(Concrete::class, ['getId' => 3, 'getRealFullPath' => '/pub/doc']);
        $link = new Link();
        $link->setInternal(3);
        $link->setInternalType('object');
        $field = $this->makeEmpty(LinkData::class, ['normalize' => ['internal' => 3]]);
        $adapter = new LinkAdapter(
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $target]),
            $this->makeAccess([3 => true])
        );

        $this->assertSame('/pub/doc', $adapter->normalize($link, $field)['fullPath']);
    }

    /**
     * @throws Exception
     */
    public function testSearchPreviewOfHiddenImageHasNoThumbnail(): void
    {
        $calls = 0;
        $image = $this->makeEmpty(Image::class, [
            'getId' => 4,
            'getThumbnail' => static function () use (&$calls): never {
                ++$calls;

                throw new Exception('thumbnail must not be built');
            },
        ]);
        $adapter = new ImageAdapter(
            $this->makeEmpty(AssetResolverInterface::class),
            $this->makeEmpty(DataServiceInterface::class, ['getPreviewFieldName' => 'preview']),
            $this->makeAccess([4 => false]),
            new TargetRefusalService()
        );

        $result = $adapter->getPreviewFieldData($image, $this->makeEmpty(ImageData::class), []);

        $this->assertSame(0, $calls);
        $this->assertEmpty($result['preview'] ?? null);
    }

    /**
     * @param array<int, ElementInterface> $elements
     * @param array<int, bool> $access
     *
     * @throws Exception
     */
    private function makeHotspot(array $elements, array $access): HotspotImageAdapter
    {
        return new HotspotImageAdapter(
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => static fn (string $type, int $id) => $elements[$id] ?? null,
            ]),
            $this->makeAccess($access),
            new TargetRefusalService()
        );
    }

    /**
     * @param array<int, bool> $access element id => may view
     *
     * @throws Exception
     */
    private function makeAccess(array $access): ElementDataServiceInterface
    {
        return $this->makeEmpty(ElementDataServiceInterface::class, [
            'getRelatedElementData' => static fn (ElementInterface $element): RelatedElementData =>
                new RelatedElementData(
                    $element->getId(),
                    'asset',
                    'name',
                    $element->getRealFullPath(),
                    true,
                    $access[$element->getId()] ?? false
                ),
        ]);
    }

    /**
     * @throws Exception
     */
    private function makeImage(int $id, string $path): Image
    {
        return $this->makeEmpty(Image::class, [
            'getId' => $id, 'getType' => 'image', 'getFullPath' => $path, 'getRealFullPath' => $path,
        ]);
    }

    /**
     * @throws Exception
     */
    private function makeHotspotField(): HotspotImageData
    {
        return $this->makeEmpty(HotspotImageData::class, [
            'normalize' => ['image' => ['id' => 5, 'type' => 'asset'], 'hotspots' => [], 'marker' => []],
        ]);
    }
}
