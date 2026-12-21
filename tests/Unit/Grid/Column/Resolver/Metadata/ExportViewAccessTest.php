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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Column\Resolver\Metadata;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\AssetServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\Metadata\AssetResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\Metadata\DataObjectResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\Metadata\DocumentResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;

/**
 * Metadata relation columns must not reveal paths of targets the export user cannot view (GHSA-pg5f-74vr-w237).
 *
 * @internal
 */
final class ExportViewAccessTest extends Unit
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function types(): array
    {
        return [
            'asset' => [Asset::class, 'asset'],
            'document' => [Document::class, 'document'],
            'object' => [Concrete::class, 'object'],
        ];
    }

    /**
     * @dataProvider types
     */
    public function testHiddenTargetPathIsNotExported(string $class, string $type): void
    {
        $this->assertNull($this->resolve($type, $this->target($class, false)));
    }

    /**
     * @dataProvider types
     */
    public function testViewableTargetPathIsExported(string $class, string $type): void
    {
        $this->assertSame('/restricted/secret', $this->resolve($type, $this->target($class, true)));
    }

    private function column(string $type): Column
    {
        return new Column('ref', null, 'metadata.' . $type, ['custom'], []);
    }

    private function row(ElementInterface $target): Asset
    {
        $row = $this->getMockBuilder(Asset::class)->disableOriginalConstructor()
            ->onlyMethods(['getMetadata'])->getMock();
        $row->method('getMetadata')->willReturn($target);

        return $row;
    }

    private function target(string $class, bool $allowed): ElementInterface
    {
        $target = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['isAllowed', 'getFullPath'])->getMock();
        $target->method('getFullPath')->willReturn('/restricted/secret');
        $target->method('isAllowed')->willReturn($allowed);

        return $target;
    }

    private function resolve(string $type, ElementInterface $target): mixed
    {
        $resolver = match ($type) {
            'asset' => new AssetResolver($this->createMock(AssetServiceInterface::class)),
            'document' => new DocumentResolver($this->createMock(DocumentServiceInterface::class)),
            'object' => new DataObjectResolver($this->createMock(DataObjectServiceInterface::class)),
        };

        return $resolver->resolveForExport($this->column($type), $this->row($target), new User())->getValue();
    }
}
