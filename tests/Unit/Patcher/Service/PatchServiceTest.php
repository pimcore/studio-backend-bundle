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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Patcher\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

final class PatchServiceTest extends Unit
{
    private MockObject&AdapterLoaderInterface $adapterLoader;

    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&ElementSaveServiceInterface $saveService;

    private MockObject&UserInterface $user;

    private PatchService $service;

    protected function setUp(): void
    {
        $this->adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->saveService = $this->createMock(ElementSaveServiceInterface::class);
        $this->user = $this->createMock(UserInterface::class);

        $this->service = new PatchService(
            $this->adapterLoader,
            $this->createMock(DataAdapterServiceInterface::class),
            $this->createMock(ElementServiceInterface::class),
            $this->createMock(JobExecutionAgentInterface::class),
            $this->createMock(ElementIndexServiceInterface::class),
            $this->saveService,
            $this->securityService,
        );
    }

    /**
     * @dataProvider writeOnlyPatchProvider
     */
    public function testObjectWritePatchWithoutSavePermissionIsDenied(array $patchData): void
    {
        $object = $this->createMock(Concrete::class);
        $object->method('getId')->willReturn(7);
        $this->securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission): void {
                if ($permission === ElementPermissions::SAVE_PERMISSION) {
                    throw new ForbiddenException('denied');
                }
            }
        );

        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->patchElement($object, ElementTypes::TYPE_OBJECT, $patchData, $this->user);
    }

    public static function writeOnlyPatchProvider(): array
    {
        return [
            'index' => [['id' => 7, 'index' => 3]],
            'childrenSortOrder' => [['id' => 7, 'childrenSortOrder' => 'desc']],
            'childrenSortBy' => [['id' => 7, 'childrenSortBy' => 'key']],
        ];
    }

    public function testObjectIndexPatchWithSavePermissionIsSaved(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->method('getId')->willReturn(7);
        $this->adapterLoader->method('loadAdapters')->willReturn([]);

        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement($object, ElementTypes::TYPE_OBJECT, ['id' => 7, 'index' => 3], $this->user);
    }
}
