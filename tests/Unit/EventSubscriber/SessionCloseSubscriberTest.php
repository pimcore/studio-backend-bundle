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
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\SessionCloseSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
final class SessionCloseSubscriberTest extends Unit
{
    private const string URL_PREFIX = '/pimcore-studio/api';

    public function testSessionIsClosedOnStudioPath(): void
    {
        $this->assertSessionSaves('/pimcore-studio/api/assets/1', 1);
    }

    public function testSessionIsClosedOnPercentEncodedPrefix(): void
    {
        $this->assertSessionSaves('/pimcore-studio/%61pi/assets/1', 1);
    }

    public function testSessionStaysOpenOnOtherPath(): void
    {
        $this->assertSessionSaves('/some/%61pi/page', 0);
    }

    private function assertSessionSaves(string $path, int $expectedSaves): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('isStarted')->willReturn(true);
        $session->expects($this->exactly($expectedSaves))->method('save');

        $request = Request::create($path);
        $request->setSession($session);

        (new SessionCloseSubscriber(self::URL_PREFIX))->onKernelControllerArguments(
            new ControllerArgumentsEvent(
                $this->createMock(HttpKernelInterface::class),
                static fn () => null,
                [],
                $request,
                HttpKernelInterface::MAIN_REQUEST
            )
        );
    }
}
