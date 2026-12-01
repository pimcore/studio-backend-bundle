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

    private function normalize(bool $isWriteable): array
    {
        $config = new ElementTreeWidgetConfig(
            id: 'studio_asset_tree_widget',
            name: 'Assets',
            contextPermissions: [],
            icon: new ElementIcon(ElementIconTypes::NAME->value, 'asset'),
            isWriteable: $isWriteable,
        );

        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);

        return $serializer->decode($serializer->serialize($config, 'json'), 'json');
    }
}
