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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\EventSubscriber;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\CorsSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
final class CorsSubscriberTest extends Unit
{
    private const string URL_PREFIX = '/pimcore-studio/api';

    private const string ORIGIN = 'https://studio.example.com';

    public function testCorsHeadersOnStudioPath(): void
    {
        $this->assertSame(self::ORIGIN, $this->respond('/pimcore-studio/api/assets/1'));
    }

    public function testCorsHeadersOnPercentEncodedPrefix(): void
    {
        $this->assertSame(self::ORIGIN, $this->respond('/pimcore-studio/%61pi/assets/1'));
    }

    public function testNoCorsHeadersOnOtherPath(): void
    {
        $this->assertNull($this->respond('/some/%61pi/page'));
    }

    private function respond(string $path): ?string
    {
        $subscriber = new CorsSubscriber(
            self::URL_PREFIX,
            $this->createMock(RouterInterface::class),
            $this->createMock(UrlMatcherInterface::class),
            [self::ORIGIN]
        );

        $request = Request::create($path);
        $request->headers->set('origin', self::ORIGIN);
        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        );

        $subscriber->onKernelResponse($event);

        return $event->getResponse()->headers->get('Access-Control-Allow-Origin');
    }
}
