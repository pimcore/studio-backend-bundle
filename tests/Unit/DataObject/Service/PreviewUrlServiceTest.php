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
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\MappedParameter\PreviewParameter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\PreviewUrlService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\PreviewGeneratorInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

final class PreviewUrlServiceTest extends Unit
{
    public function testChecksViewPermissionOnLoadedObject(): void
    {
        $user = $this->createMock(UserInterface::class);

        $class = new ClassDefinition();
        $class->setPreviewGeneratorReference(PreviewUrlServiceTestGenerator::class);

        $object = $this->createMock(Concrete::class);
        $object->method('getClass')->willReturn($class);

        $resolver = $this->createMock(ServiceResolverInterface::class);
        $resolver->method('getElementById')->willReturn($object);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $security->expects($this->once())
            ->method('hasElementPermission')
            ->with($object, $user, ElementPermissions::VIEW_PERMISSION);

        $service = new PreviewUrlService(
            $this->createMock(PreviewGeneratorInterface::class),
            $resolver,
            $security
        );

        $url = $service->getPreviewUrl(new PreviewParameter(5));

        $this->assertStringContainsString('pimcore_object_preview=5', $url);
    }

    public function testForbiddenStopsBeforeGeneratingUrl(): void
    {
        $user = $this->createMock(UserInterface::class);

        $defaultGenerator = $this->createMock(PreviewGeneratorInterface::class);
        $defaultGenerator->expects($this->never())->method('generatePreviewUrl');

        $object = $this->createMock(Concrete::class);
        $object->expects($this->never())->method('getClass');

        $resolver = $this->createMock(ServiceResolverInterface::class);
        $resolver->method('getElementById')->willReturn($object);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $security->method('hasElementPermission')->willThrowException(new ForbiddenException());

        $service = new PreviewUrlService($defaultGenerator, $resolver, $security);

        $this->expectException(ForbiddenException::class);
        $service->getPreviewUrl(new PreviewParameter(5));
    }
}

/**
 * @internal
 */
final class PreviewUrlServiceTestGenerator implements PreviewGeneratorInterface
{
    public function generatePreviewUrl(Concrete $object, array $params): string
    {
        return '/preview?a=b';
    }

    public function getPreviewConfig(Concrete $object): array
    {
        return [];
    }
}
