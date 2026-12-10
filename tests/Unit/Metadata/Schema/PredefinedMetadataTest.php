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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Schema;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Schema\PredefinedMetadata;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
final class PredefinedMetadataTest extends Unit
{
    public function testReadOnlyMetadataSerializesIsWriteableAsDocumented(): void
    {
        $data = $this->serializeAndDecode($this->createMetadata('1', false));

        $this->assertArrayHasKey('isWriteable', $data);
        $this->assertFalse($data['isWriteable']);
        $this->assertFalse($data['writeable']);
    }

    public function testWriteableMetadataSerializesIsWriteable(): void
    {
        $data = $this->serializeAndDecode($this->createMetadata('1', true));

        $this->assertTrue($data['isWriteable']);
        $this->assertTrue($data['writeable']);
    }

    public function testMetadataCollectionSerializesIsWriteablePerItem(): void
    {
        $data = $this->serializeAndDecode([
            $this->createMetadata('config-defined', false),
            $this->createMetadata('settings-store', true),
        ]);

        $this->assertCount(2, $data);
        $this->assertSame('config-defined', $data[0]['id']);
        $this->assertFalse($data[0]['isWriteable']);
        $this->assertSame('settings-store', $data[1]['id']);
        $this->assertTrue($data[1]['isWriteable']);
    }

    private function createMetadata(string $id, bool $isWriteable): PredefinedMetadata
    {
        return new PredefinedMetadata(
            id: $id,
            name: 'copyright',
            description: null,
            type: 'input',
            targetSubType: null,
            data: null,
            config: null,
            language: null,
            group: null,
            creationDate: null,
            modificationDate: null,
            isWriteable: $isWriteable,
        );
    }

    private function serializeAndDecode(mixed $value): array
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);

        return $serializer->decode($serializer->serialize($value, 'json'), 'json');
    }
}
