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

use ArrayObject;
use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\ReplaceService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Schedule\Task;
use Pimcore\Model\UserInterface;
use RuntimeException;
use Throwable;
use function in_array;

final class ReplaceServiceTest extends Unit
{
    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&Concrete $source;

    private MockObject&Concrete $target;

    private ReplaceService $service;

    /** @var string[] */
    private array $requested = [];

    /** @var string[] */
    private array $denied = [];

    protected function setUp(): void
    {
        $this->source = $this->createMock(Concrete::class);
        $this->target = $this->createMock(Concrete::class);
        // the copy step starts with getLatestVersion() on the source (delegated through __call):
        // stop there, so the core copy logic never runs in a unit test
        $this->source->method('__call')->willThrowException(new RuntimeException('copy reached'));

        $source = $this->source;
        $target = $this->target;
        $objectService = $this->createMock(DataObjectServiceInterface::class);
        $objectService->method('getDataObjectElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);

        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(function ($element, $user, string $permission): void {
                if ($element !== $this->target) {
                    return;
                }
                $this->requested[] = $permission;
                if (in_array($permission, $this->denied, true)) {
                    throw new ForbiddenException();
                }
            });

        $this->service = new ReplaceService($objectService, $this->securityService);
    }

    public function testMissingSavePermissionOnTargetIsForbidden(): void
    {
        $this->target->method('isPublished')->willReturn(false);
        $this->target->expects($this->never())->method('save');
        $this->denied = ['save'];

        $this->expectException(ForbiddenException::class);

        $this->service->replaceContents(1, 2);
    }

    public function testPublishedTargetWithoutPublishPermissionIsForbidden(): void
    {
        $this->target->method('isPublished')->willReturn(true);
        $this->target->expects($this->never())->method('save');
        $this->denied = ['publish'];

        $this->expectException(ForbiddenException::class);

        $this->service->replaceContents(1, 2);
    }

    public function testPublishedTargetRequestsCreateSaveAndPublish(): void
    {
        $this->target->method('isPublished')->willReturn(true);

        try {
            $this->service->replaceContents(1, 2);
        } catch (ElementSavingFailedException) {
            // the copy step was reached (stopped by the seam in setUp)
        }

        $this->assertContains('create', $this->requested);
        $this->assertContains('save', $this->requested);
        $this->assertContains('publish', $this->requested);
    }

    public function testUnpublishedTargetDoesNotRequirePublish(): void
    {
        $this->target->method('isPublished')->willReturn(false);
        $this->denied = ['publish'];

        try {
            $this->service->replaceContents(1, 2);
        } catch (ElementSavingFailedException) {
            // the copy step was reached (stopped by the seam in setUp)
        }

        $this->assertContains('create', $this->requested);
        $this->assertContains('save', $this->requested);
        $this->assertNotContains('publish', $this->requested);
    }

    public function testCopyStepReceivesTargetScheduledTasks(): void
    {
        $tasks = [new Task(), new Task()];
        // shared by reference, so it also records calls made on a clone of the source
        $record = new ArrayObject(['set' => [], 'receivers' => [], 'getCalls' => 0]);

        $source = new class($record) extends Concrete {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function getLatestVersion(...$arguments): mixed
            {
                return null;
            }

            public function getScheduledTasks(): array
            {
                $this->record['getCalls'] = $this->record['getCalls'] + 1;

                return [new Task()];
            }

            public function setScheduledTasks(array $scheduledTasks): static
            {
                $set = $this->record['set'];
                $set[] = $scheduledTasks;
                $this->record['set'] = $set;
                $receivers = $this->record['receivers'];
                $receivers[] = spl_object_id($this);
                $this->record['receivers'] = $receivers;

                return $this;
            }
        };

        $target = $this->createMock(Concrete::class);
        $target->method('isPublished')->willReturn(false);
        $target->method('getScheduledTasks')->willReturn($tasks);

        $objectService = $this->createMock(DataObjectServiceInterface::class);
        $objectService->method('getDataObjectElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);
        $service = new ReplaceService($objectService, $this->securityService);

        try {
            $service->replaceContents(1, 2);
        } catch (Throwable) {
            // the core copy needs a booted kernel; only what happened before it matters here
        }

        $this->assertSame([$tasks], $record['set']);
        // the tasks go to a distinct clone; the live source object is never touched
        $this->assertCount(1, $record['receivers']);
        $this->assertNotSame(spl_object_id($source), $record['receivers'][0]);
        $this->assertSame(0, $record['getCalls']);
    }

    public function testPropertiesDeniedKeepsTargetProperties(): void
    {
        $targetProps = ['target-prop'];
        $record = $this->runReplace($targetProps, ['properties']);

        $this->assertSame([$targetProps], $record['set']);
        $this->assertNotSame($record['sourceId'], $record['receivers'][0]);
    }

    public function testPropertiesAllowedDoesNotOverrideSourceProperties(): void
    {
        $record = $this->runReplace(['target-prop'], []);

        $this->assertSame([], $record['set']);
    }

    /**
     * @param array<int, mixed> $targetProps
     * @param string[] $denied
     */
    private function runReplace(array $targetProps, array $denied): ArrayObject
    {
        $record = new ArrayObject(['set' => [], 'receivers' => [], 'sourceId' => 0]);

        $source = new class($record) extends Concrete {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function getLatestVersion(...$arguments): mixed
            {
                return null;
            }

            public function setScheduledTasks(array $scheduledTasks): static
            {
                return $this;
            }

            public function setProperties(?array $properties): static
            {
                $set = $this->record['set'];
                $set[] = $properties;
                $this->record['set'] = $set;
                $receivers = $this->record['receivers'];
                $receivers[] = spl_object_id($this);
                $this->record['receivers'] = $receivers;

                return $this;
            }
        };
        $record['sourceId'] = spl_object_id($source);

        $target = $this->createMock(Concrete::class);
        $target->method('isPublished')->willReturn(false);
        $target->method('getProperties')->willReturn($targetProps);

        $objectService = $this->createMock(DataObjectServiceInterface::class);
        $objectService->method('getDataObjectElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use ($denied): void {
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException();
                }
            });

        try {
            (new ReplaceService($objectService, $securityService))->replaceContents(1, 2);
        } catch (Throwable) {
            // the core copy needs a booted kernel; only what happened before it matters here
        }

        return $record;
    }

    public function testFullyPermittedReplaceReachesCopyStep(): void
    {
        $this->target->method('isPublished')->willReturn(true);

        $this->expectException(ElementSavingFailedException::class);

        $this->service->replaceContents(1, 2);
    }
}
