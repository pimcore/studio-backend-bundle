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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ImageGalleryAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\ClassDefinition\Data\ImageGallery as ImageGalleryDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\ImageGallery;
use Pimcore\Model\User;
use ReflectionClass;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Localized gallery export must check and serialize the same (column locale) value.
 *
 * @internal
 */
final class DataServiceGalleryExportTest extends Unit
{
    private function image(string $path, bool $allowed): Image
    {
        $image = $this->createMock(Image::class);
        $image->method('getFrontendFullPath')->willReturn($path);
        $image->method('getRealFullPath')->willReturn($path);
        $image->method('isAllowed')->willReturn($allowed);

        return $image;
    }

    private function gallery(Image ...$images): ImageGallery
    {
        return new ImageGallery(array_map(static fn (Image $i) => new Hotspotimage($i), $images));
    }

    /**
     * @throws Exception
     */
    private function export(?ImageGallery $columnGallery, ?ImageGallery $currentGallery): string
    {
        $definition = $this->getMockBuilder(ImageGalleryDefinition::class)
            ->onlyMethods(['getDataFromObjectParam'])
            ->getMock();
        $definition->setName('gallery');
        $definition->method('getDataFromObjectParam')->willReturnCallback(
            static fn (object $object, array $params) => ($params['language'] ?? null) === 'de'
                ? $columnGallery
                : $currentGallery
        );

        $object = $this->createMock(Concrete::class);
        $object->method('get')->willReturnCallback(
            static fn (string $key, ?string $language = null) => $language === 'de' ? $columnGallery : $currentGallery
        );

        $adapter = (new ReflectionClass(ImageGalleryAdapter::class))->newInstanceWithoutConstructor();
        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $adapterService->method('tryDataAdapter')->willReturn($adapter);

        $service = new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapterService,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(LabelLanguageResolverInterface::class),
            $this->createMock(TranslatorInterface::class)
        );

        return $service->getExportFieldValue(
            $object,
            $definition,
            'gallery',
            new FieldContextData(legacyParameters: ['language' => 'de'], user: new User())
        );
    }

    public function testRestrictedImageOfCurrentLocaleIsNotExported(): void
    {
        $result = $this->export(
            $this->gallery($this->image('/ok/a.jpg', true)),
            $this->gallery($this->image('/restricted/secret.jpg', false))
        );

        $this->assertStringContainsString('/ok/a.jpg', $result);
        $this->assertStringNotContainsString('/restricted/secret.jpg', $result);
    }

    public function testEmptyColumnLocaleGalleryDoesNotExportCurrentLocaleRestrictedImage(): void
    {
        $result = $this->export(
            $this->gallery(),
            $this->gallery($this->image('/restricted/secret.jpg', false))
        );

        $this->assertStringNotContainsString('/restricted/secret.jpg', $result);
    }

    public function testViewableColumnLocaleGalleryIsExportedAsBefore(): void
    {
        $result = $this->export(
            $this->gallery($this->image('/ok/a.jpg', true), $this->image('/ok/b.jpg', true)),
            $this->gallery($this->image('/other/c.jpg', true))
        );

        $this->assertSame('/ok/a.jpg, /ok/b.jpg', $result);
    }

    public function testReverseObjectRelationExportsOnlyViewableTargets(): void
    {
        $viewable = $this->createMock(Concrete::class);
        $viewable->method('getRealFullPath')->willReturn('/objects/visible');
        $viewable->method('isAllowed')->willReturn(true);
        $hidden = $this->createMock(Concrete::class);
        $hidden->method('getRealFullPath')->willReturn('/objects/hidden');
        $hidden->method('isAllowed')->willReturn(false);

        $definition = $this->getMockBuilder(ReverseObjectRelation::class)
            ->onlyMethods(['getDataFromObjectParam'])
            ->getMock();
        $definition->setName('reverse');
        $definition->method('getDataFromObjectParam')->willReturn([$viewable, $hidden]);

        $object = $this->createMock(Concrete::class);
        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $service = new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapterService,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(LabelLanguageResolverInterface::class),
            $this->createMock(TranslatorInterface::class)
        );

        $result = $service->getExportFieldValue($object, $definition, 'reverse', new FieldContextData(user: new User()));

        $this->assertSame('/objects/visible', $result);
    }
}
