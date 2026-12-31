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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Setting\Admin\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Hydrator\SettingsHydrator;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Assets;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Branding;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\UpdateSettings;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;

/**
 * @internal
 */
final class SettingsHydratorTest extends Unit
{
    private const string ASSET = 'asset';

    public function testHydrateReturnsNoReferenceForADeletedAsset(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn(null);

        $settings = $this->hydrator($serviceResolver)->hydrate([
            'branding' => [
                'custom_logo' => ['type' => self::ASSET, 'id' => 999999],
                'login_screen_custom_background_image' => ['type' => self::ASSET, 'id' => 999998],
            ],
        ]);

        $this->assertNull($settings->getBranding()->getCustomLogo());
        $this->assertNull($settings->getBranding()->getLoginScreenCustomBackgroundImage());
    }

    public function testHydrateReturnsTheReferenceOfAnExistingAsset(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createMock(Image::class));

        $settings = $this->hydrator($serviceResolver)->hydrate([
            'branding' => ['custom_logo' => ['type' => self::ASSET, 'id' => 5]],
        ]);

        $this->assertSame(5, $settings->getBranding()->getCustomLogo()?->getId());
    }

    public function testDehydrateKeepsAnExistingImageAsset(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($this->createMock(Image::class));

        $data = $this->hydrator($serviceResolver)->dehydrate($this->updateSettings(self::ASSET, 5));

        $this->assertSame(['type' => self::ASSET, 'id' => 5], $data['branding']['custom_logo']);
        $this->assertSame(['type' => self::ASSET, 'id' => 5], $data['branding']['login_screen_custom_background_image']);
    }

    public function testDehydrateAcceptsNoReference(): void
    {
        $update = new UpdateSettings(new Branding('', ''), new Assets(false, false));

        $data = $this->hydrator($this->createMock(ServiceResolverInterface::class))->dehydrate($update);

        $this->assertNull($data['branding']['custom_logo']);
        $this->assertNull($data['branding']['login_screen_custom_background_image']);
    }

    public function testDehydrateRefusesAnAssetThatDoesNotExist(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn(null);

        $this->expectException(NotFoundException::class);

        $this->hydrator($serviceResolver)->dehydrate($this->updateSettings(self::ASSET, 999999));
    }

    public function testDehydrateRefusesAnAssetThatIsNoImage(): void
    {
        $text = $this->createMock(Asset::class);
        $text->method('getType')->willReturn('text');
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($text);

        $this->expectException(InvalidElementTypeException::class);
        $this->expectExceptionMessage('Invalid asset type: text');

        $this->hydrator($serviceResolver)->dehydrate($this->updateSettings(self::ASSET, 7));
    }

    public function testDehydrateRefusesAnElementThatIsNoAsset(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->expects($this->never())->method('getElementById');

        $this->expectException(InvalidElementTypeException::class);

        $this->hydrator($serviceResolver)->dehydrate($this->updateSettings('document', 5));
    }

    private function hydrator(ServiceResolverInterface $serviceResolver): SettingsHydrator
    {
        $elementDataService = $this->createMock(ElementDataServiceInterface::class);
        $elementDataService->method('getRelatedElementData')->willReturn(
            new RelatedElementData(5, self::ASSET, 'image', '/logo.png')
        );

        return new SettingsHydrator($elementDataService, $serviceResolver);
    }

    private function updateSettings(string $type, int $id): UpdateSettings
    {
        $reference = new RelatedElementData($id, $type, 'image', '/logo.png');

        return new UpdateSettings(
            new Branding('', '', $reference, $reference),
            new Assets(false, false)
        );
    }
}
