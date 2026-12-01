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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Perspective\Schema;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Schema\ElementTreeWidgetConfig;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
final class ElementTreeWidgetConfigTest extends Unit
{
    public function testReadOnlyWidgetSerializesIsWriteableAsDocumented(): void
    {
        $data = $this->normalize(false);

        $this->assertArrayHasKey('isWriteable', $data);
        $this->assertFalse($data['isWriteable']);
        $this->assertFalse($data['writeable']);
    }

    public function testWriteableWidgetSerializesIsWriteable(): void
    {
        $data = $this->normalize(true);

        $this->assertTrue($data['isWriteable']);
        $this->assertTrue($data['writeable']);
    }

    public function testWidgetCollectionSerializesIsWriteablePerWidget(): void
    {
        $data = $this->serializeAndDecode([
            $this->createConfig('studio_asset_tree_widget', false),
            $this->createConfig('custom_asset_tree_widget', true),
        ]);

        $this->assertCount(2, $data);
        $this->assertSame('studio_asset_tree_widget', $data[0]['id']);
        $this->assertFalse($data[0]['isWriteable']);
        $this->assertSame('custom_asset_tree_widget', $data[1]['id']);
        $this->assertTrue($data[1]['isWriteable']);
    }

    private function normalize(bool $isWriteable): array
    {
        return $this->serializeAndDecode($this->createConfig('studio_asset_tree_widget', $isWriteable));
    }

    private function createConfig(string $id, bool $isWriteable): ElementTreeWidgetConfig
    {
        return new ElementTreeWidgetConfig(
            id: $id,
            name: 'Assets',
            contextPermissions: [],
            icon: new ElementIcon(ElementIconTypes::NAME->value, 'asset'),
            isWriteable: $isWriteable,
        );
    }

    private function serializeAndDecode(mixed $value): array
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);

        return $serializer->decode($serializer->serialize($value, 'json'), 'json');
    }
}
