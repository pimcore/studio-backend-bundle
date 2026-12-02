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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\RecycleBin\ExecutionEngine;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Extractor\JobRunExtractorInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStepInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\PublishServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UserTopicServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\ExecutionEngine\Handler\RestoreItemsHandler;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\ExecutionEngine\Messages\RestoreItemsMessage;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RecycleBinServiceInterface;
use Pimcore\Model\User;
use ReflectionProperty;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
final class RestoreItemsHandlerTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testRestoresEveryItemWithTheJobOwner(): void
    {
        $user = new User();
        $restored = [];

        $userResolver = $this->createMock(UserResolverInterface::class);
        $userResolver->method('getById')->with(7)->willReturn($user);

        $service = $this->createMock(RecycleBinServiceInterface::class);
        $service->method('restoreItem')->willReturnCallback(
            function (int $id, mixed $givenUser) use (&$restored, $user): array {
                $this->assertSame($user, $givenUser);
                $restored[] = $id;

                return [];
            }
        );

        $this->createHandler($service, $userResolver, 7)(new RestoreItemsMessage(1, 0));

        $this->assertSame([3, 4], $restored);
    }

    /**
     * @throws Exception
     */
    public function testAbortsWithoutRestoringWhenTheOwnerCannotBeFound(): void
    {
        $userResolver = $this->createMock(UserResolverInterface::class);
        $userResolver->method('getById')->willReturn(null);

        $service = $this->createMock(RecycleBinServiceInterface::class);
        $service->expects($this->never())->method('restoreItem');

        $this->expectException(Exception::class);
        $this->createHandler($service, $userResolver, 7)(new RestoreItemsMessage(1, 0));
    }

    /**
     * @throws Exception
     */
    public function testAbortsWithoutRestoringWhenTheJobHasNoOwner(): void
    {
        // The owner id is set to null when the owning user is deleted, the resolver only accepts an int
        $userResolver = $this->createMock(UserResolverInterface::class);
        $userResolver->expects($this->never())->method('getById');

        $service = $this->createMock(RecycleBinServiceInterface::class);
        $service->expects($this->never())->method('restoreItem');

        $this->expectException(Exception::class);
        $this->createHandler($service, $userResolver, null)(new RestoreItemsMessage(1, 0));
    }

    private function createHandler(
        RecycleBinServiceInterface $service,
        UserResolverInterface $userResolver,
        ?int $ownerId
    ): RestoreItemsHandler {
        $handler = new RestoreItemsHandler(
            $service,
            $this->createMock(PublishServiceInterface::class),
            $this->createMock(UserTopicServiceInterface::class),
            $userResolver,
        );
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturn('aborted');
        $handler->setTranslator($translator);
        $handler->setJobRunRepository($this->createMock(JobRunRepositoryInterface::class));
        $handler->setJobRunExtractor($this->createJobRunExtractor($ownerId));

        return $handler;
    }

    private function createJobRunExtractor(?int $ownerId): JobRunExtractorInterface
    {
        $jobRun = new JobRun($ownerId);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRun->setCurrentStep(0);
        $jobRun->setTotalElements(2);
        $jobRun->setJob(new Job(
            name: 'job',
            steps: [new JobStep('step', RestoreItemsMessage::class, '', [])],
            environmentData: []
        ));
        (new ReflectionProperty(JobRun::class, 'id'))->setValue($jobRun, 1);

        $jobStep = $this->createMock(JobStepInterface::class);
        $jobStep->method('getName')->willReturn('step');
        $jobStep->method('getConfig')->willReturn([StepConfig::ITEMS_TO_RESTORE->value => [3, 4]]);

        $extractor = $this->createMock(JobRunExtractorInterface::class);
        $extractor->method('getJobRun')->willReturn($jobRun);
        $extractor->method('getJobStep')->willReturn($jobStep);

        return $extractor;
    }
}
