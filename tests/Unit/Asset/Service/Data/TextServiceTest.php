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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Asset\Service\Data;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Encoder\TextEncoderInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\Data\TextService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Asset;
use Pimcore\Model\UserInterface;

final class TextServiceTest extends Unit
{
    public function testChecksViewPermissionOnLoadedAsset(): void
    {
        $asset = $this->createMock(Asset::class);
        $user = $this->createMock(UserInterface::class);

        $resolver = $this->createMock(ServiceResolverInterface::class);
        $resolver->method('getElementById')->willReturn($asset);

        $encoder = $this->createMock(TextEncoderInterface::class);
        $encoder->method('encodeUTF8')->willReturn('content');

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $security->expects($this->once())
            ->method('hasElementPermission')
            ->with($asset, $user, ElementPermissions::VIEW_PERMISSION);

        $service = new TextService($resolver, $encoder, $security);

        $this->assertSame('content', $service->getUTF8EncodedData(1));
    }

    public function testForbiddenStopsBeforeEncoding(): void
    {
        $asset = $this->createMock(Asset::class);
        $user = $this->createMock(UserInterface::class);

        $resolver = $this->createMock(ServiceResolverInterface::class);
        $resolver->method('getElementById')->willReturn($asset);

        $encoder = $this->createMock(TextEncoderInterface::class);
        $encoder->expects($this->never())->method('encodeUTF8');

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $security->method('hasElementPermission')->willThrowException(new ForbiddenException());

        $service = new TextService($resolver, $encoder, $security);

        $this->expectException(ForbiddenException::class);
        $service->getUTF8EncodedData(1);
    }
}
