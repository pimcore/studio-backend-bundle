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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Setting\Admin\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ThumbnailServiceInterface as AssetThumbnailServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Hydrator\SettingsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Assets;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Branding;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Settings;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Service\ThumbnailService;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\Asset\Image\ThumbnailInterface;

/**
 * @internal
 */
final class ThumbnailServiceTest extends Unit
{
    public function testAssetThatDoesNotExistGivesNoThumbnail(): void
    {
        $paths = $this->service(null)->getThumbnails();

        $this->assertNull($paths->getCustomLogo());
        $this->assertNull($paths->getCustomLogoSmall());
        $this->assertNull($paths->getLoginScreenCustomBackgroundImage());
    }

    public function testAssetThatIsNoImageGivesNoThumbnail(): void
    {
        $text = $this->createMock(Asset::class);
        $text->method('getType')->willReturn('text');

        $paths = $this->service($text)->getThumbnails();

        $this->assertNull($paths->getCustomLogo());
        $this->assertNull($paths->getCustomLogoSmall());
        $this->assertNull($paths->getLoginScreenCustomBackgroundImage());
    }

    public function testImageAssetGivesItsThumbnailPath(): void
    {
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPath')->willReturn('/thumb.png');

        $paths = $this->service($this->createMock(Image::class), $thumbnail)->getThumbnails();

        $this->assertSame('/thumb.png', $paths->getCustomLogo());
        $this->assertSame('/thumb.png', $paths->getCustomLogoSmall());
        $this->assertSame('/thumb.png', $paths->getLoginScreenCustomBackgroundImage());
    }

    private function service(?Asset $asset, ?ThumbnailInterface $thumbnail = null): ThumbnailService
    {
        $assetResolver = $this->createMock(AssetResolverInterface::class);
        $assetResolver->method('getById')->willReturn($asset);

        $assetThumbnailService = $this->createMock(AssetThumbnailServiceInterface::class);
        if ($thumbnail !== null) {
            $assetThumbnailService->method('getThumbnailFromConfiguration')->willReturn($thumbnail);
        }

        $reference = new RelatedElementData(5, 'asset', 'image', '/logo.png');
        $hydrator = $this->createMock(SettingsHydratorInterface::class);
        $hydrator->method('hydrate')->willReturn(
            new Settings(new Branding('', '', $reference, $reference), new Assets(false, false), true)
        );

        return new ThumbnailService(
            $assetThumbnailService,
            $assetResolver,
            $hydrator,
            $this->createMock(SettingRepositoryInterface::class)
        );
    }
}
