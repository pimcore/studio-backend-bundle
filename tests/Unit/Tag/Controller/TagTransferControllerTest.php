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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Tag\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\ExportController;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\ImportController;
use Pimcore\Bundle\StudioBackendBundle\Tag\Schema\TagImportResult;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagTransferServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use ReflectionAttribute;
use ReflectionException;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Export and import of the tag tree need the same permission as editing tags.
 *
 * @internal
 */
final class TagTransferControllerTest extends Unit
{
    /**
     * @return iterable<string, array{class-string, string, string, string}>
     */
    public static function actionProvider(): iterable
    {
        yield 'export' => [ExportController::class, 'exportTags', '/tags/export', 'GET'];
        yield 'import' => [ImportController::class, 'importTags', '/tags/import', 'POST'];
    }

    /**
     * @dataProvider actionProvider
     *
     * @param class-string $controllerClass
     *
     * @throws ReflectionException
     */
    public function testRequiresTagConfigurationPermission(string $controllerClass, string $action): void
    {
        $granted = array_map(
            static fn (ReflectionAttribute $attribute): mixed => $attribute->newInstance()->attribute,
            (new ReflectionMethod($controllerClass, $action))->getAttributes(IsGranted::class)
        );

        $this->assertSame([UserPermissions::TAGS_CONFIGURATION->value], $granted);
    }

    /**
     * GET /tags/{id} has no requirement on {id}, so the static routes must be matched first.
     *
     * @dataProvider actionProvider
     *
     * @param class-string $controllerClass
     *
     * @throws ReflectionException
     */
    public function testRouteIsMatchedBeforeTheTagIdRoute(
        string $controllerClass,
        string $action,
        string $path,
        string $method
    ): void {
        $routes = (new ReflectionMethod($controllerClass, $action))->getAttributes(Route::class);
        $this->assertCount(1, $routes);
        $route = $routes[0]->newInstance();

        $this->assertSame($path, $route->getPath());
        $this->assertSame([$method], $route->getMethods());
        $this->assertGreaterThan(0, (int) $route->getPriority());
    }

    public function testImportHandsTheUploadedFileToTheServiceUnread(): void
    {
        $file = $this->createMock(UploadedFile::class);
        $file->expects($this->never())->method('getSize');
        $file->expects($this->never())->method('getContent');
        $result = new TagImportResult(2, 1);
        $service = $this->createMock(TagTransferServiceInterface::class);
        $service->expects($this->once())
            ->method('importTags')
            ->with($this->identicalTo($file))
            ->willReturn($result);
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('serialize')
            ->with($this->identicalTo($result))
            ->willReturn('{"created":2,"existing":1}');

        $response = (new ImportController($serializer, $service))->importTags($file);

        $this->assertSame('{"created":2,"existing":1}', $response->getContent());
    }
}
