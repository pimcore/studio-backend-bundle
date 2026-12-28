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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Controller\DefinitionConfiguration;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Class\Controller\DefinitionConfiguration\TextLayoutController;
use Pimcore\Bundle\StudioBackendBundle\Class\MappedParameter\TextLayoutPreviewParameters;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\LayoutServiceInterface;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

final class TextLayoutControllerTest extends Unit
{
    private const BODY = '<p>x</p><script>a()</script>';

    private function preview(): Response
    {
        $service = $this->createMock(LayoutServiceInterface::class);
        $service->method('getTextLayoutPreview')->willReturn(self::BODY);
        $controller = new TextLayoutController($this->createMock(SerializerInterface::class), $service);

        return $controller->getPreview(new TextLayoutPreviewParameters('Car', html: self::BODY));
    }

    public function testBodyIsPassedThrough(): void
    {
        $this->assertSame(self::BODY, $this->preview()->getContent());
    }

    public function testResponseIsConfined(): void
    {
        $headers = $this->preview()->headers;
        $csp = (string) $headers->get('Content-Security-Policy');
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringNotContainsString('allow-scripts', $csp);
        $this->assertStringNotContainsString('allow-same-origin', $csp);
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('text/html', (string) $headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $headers->get('Content-Disposition'));
    }

    public function testRouteAndPermissionUnchanged(): void
    {
        $method = new ReflectionMethod(TextLayoutController::class, 'getPreview');
        $route = $method->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame(['GET'], $route->getMethods());
        $this->assertCount(1, $method->getAttributes(IsGranted::class));
    }
}
