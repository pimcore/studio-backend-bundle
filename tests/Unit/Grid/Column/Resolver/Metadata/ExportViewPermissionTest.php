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
use Pimcore\Model\DataObject;
use Pimcore\Model\Document;
use Pimcore\Model\UserInterface;

final class ExportViewPermissionTest extends Unit
{
    private const PATH = '/restricted/secret';

    public function testAssetExportHidesPathWithoutView(): void
    {
        $resolver = new AssetResolver($this->createMock(AssetServiceInterface::class));
        $this->assertStringNotContainsString(self::PATH, $this->export($resolver, Asset::class, false));
    }

    public function testAssetExportKeepsPathWithView(): void
    {
        $resolver = new AssetResolver($this->createMock(AssetServiceInterface::class));
        $this->assertSame(self::PATH, $this->export($resolver, Asset::class, true));
    }

    public function testDocumentExportHidesPathWithoutView(): void
    {
        $resolver = new DocumentResolver($this->createMock(DocumentServiceInterface::class));
        $this->assertStringNotContainsString(self::PATH, $this->export($resolver, Document::class, false));
    }

    public function testDocumentExportKeepsPathWithView(): void
    {
        $resolver = new DocumentResolver($this->createMock(DocumentServiceInterface::class));
        $this->assertSame(self::PATH, $this->export($resolver, Document::class, true));
    }

    public function testDataObjectExportHidesPathWithoutView(): void
    {
        $resolver = new DataObjectResolver($this->createMock(DataObjectServiceInterface::class));
        $this->assertStringNotContainsString(self::PATH, $this->export($resolver, DataObject::class, false));
    }

    public function testDataObjectExportKeepsPathWithView(): void
    {
        $resolver = new DataObjectResolver($this->createMock(DataObjectServiceInterface::class));
        $this->assertSame(self::PATH, $this->export($resolver, DataObject::class, true));
    }

    private function export(object $resolver, string $targetClass, bool $viewable): string
    {
        $user = $this->createMock(UserInterface::class);
        $target = $this->createMock($targetClass);
        $target->method('getFullPath')->willReturn(self::PATH);
        $target->method('isAllowed')->willReturn($viewable);

        $asset = $this->createMock(Asset::class);
        $asset->method('getMetadata')->willReturn($target);

        $column = new Column('ref', null, 'metadata.x', ['custom'], []);

        $value = $resolver->resolveForExport($column, $asset, $user)->getValue();

        return (string) $value;
    }
}
