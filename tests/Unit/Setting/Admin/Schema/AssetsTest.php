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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Setting\Admin\Schema;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Assets;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Branding;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema\Settings;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
final class AssetsTest extends Unit
{
    public function testAssetsSerializeTheDocumentedKeys(): void
    {
        $data = $this->serializeAndDecode(new Assets(true, false));

        $this->assertArrayHasKey('hide_edit_image', $data);
        $this->assertArrayHasKey('disable_tree_preview', $data);
        $this->assertTrue($data['hide_edit_image']);
        $this->assertFalse($data['disable_tree_preview']);
    }

    public function testAssetsKeepTheKeysExistingClientsRead(): void
    {
        $data = $this->serializeAndDecode(new Assets(false, true));

        $this->assertFalse($data['hideEditImage']);
        $this->assertTrue($data['disableTreePreview']);
    }

    public function testAdminSettingsSerializeTheDocumentedAssetKeys(): void
    {
        $data = $this->serializeAndDecode(
            new Settings(new Branding('#CCCCCC', '#FFCC00'), new Assets(false, true), true)
        );

        $this->assertFalse($data['assets']['hide_edit_image']);
        $this->assertTrue($data['assets']['disable_tree_preview']);
    }

    public function testAssetsDeserializeTheDocumentedKeys(): void
    {
        $assets = (new Serializer([new ObjectNormalizer()], [new JsonEncoder()]))->deserialize(
            '{"hide_edit_image":true,"disable_tree_preview":true}',
            Assets::class,
            'json'
        );

        $this->assertTrue($assets->getHideEditImage());
        $this->assertTrue($assets->getDisableTreePreview());
    }

    private function serializeAndDecode(mixed $value): array
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);

        return $serializer->decode($serializer->serialize($value, 'json'), 'json');
    }
}
