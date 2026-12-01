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
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Hydrator\SettingsHydrator;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\UpdateSettings;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Service\SettingsService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
final class SettingsServiceRoundTripTest extends Unit
{
    private const string SAVE_PAYLOAD = '{
        "branding": {"backgroundShade": "#CCCCCC", "brandColor": "#FFCC00"},
        "assets": {"hide_edit_image": true, "disable_tree_preview": false}
    }';

    public function testSavedAssetOptionsComeBackUnderTheDocumentedKeys(): void
    {
        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, new ReflectionExtractor())],
            [new JsonEncoder()]
        );
        $repository = $this->inMemoryRepository();
        $service = new SettingsService(
            $repository,
            new SettingsHydrator(
                $this->createMock(ElementDataServiceInterface::class),
                $this->createMock(ServiceResolverInterface::class)
            ),
            new EventDispatcher()
        );

        $service->updateAdminSettings(
            $serializer->deserialize(self::SAVE_PAYLOAD, UpdateSettings::class, 'json')
        );
        $response = $serializer->decode($serializer->serialize($service->getAdminSettings(), 'json'), 'json');

        $this->assertSame(
            ['hide_edit_image' => true, 'disable_tree_preview' => false],
            $repository->getConfiguration()['assets']
        );
        $this->assertTrue($response['assets']['hide_edit_image']);
        $this->assertArrayHasKey('disable_tree_preview', $response['assets']);
        $this->assertFalse($response['assets']['disable_tree_preview']);
    }

    private function inMemoryRepository(): SettingRepositoryInterface
    {
        return new class() implements SettingRepositoryInterface {
            private array $stored = [];

            public function getConfiguration(): array
            {
                return $this->stored + ['isWriteable' => true];
            }

            public function saveConfiguration(array $values): void
            {
                $this->stored = $values;
            }
        };
    }
}
