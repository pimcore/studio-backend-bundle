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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Bundle\CustomReport\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\ExecutionEngine\AutomationAction\Messenger\Messages\CsvCollectionMessage;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\ExecutionEngine\Util\JobSteps as CustomReportJobSteps;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\CustomReportConfigServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\ExportJobService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\AutomationAction\Messenger\Messages\XlsxCreationMessage;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\Util\JobSteps;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use ReflectionProperty;

/**
 * @internal
 */
final class ExportJobServiceTest extends Unit
{
    private const int USER_ID = 7;

    private const int JOB_RUN_ID = 42;

    public function testStartsAJobThatCollectsTheReportRowsBeforeTheCreationStep(): void
    {
        $exportParameter = new ExportParameter(name: 'sales', includeHeaders: true);
        $creationStep = $this->createCreationStep();

        $customReportConfigService = $this->createMock(CustomReportConfigServiceInterface::class);
        $customReportConfigService->expects($this->once())->method('getAllowedReport')->with('sales');

        $startedJob = null;
        $startedFor = null;
        $startedContext = null;
        $jobExecutionAgent = $this->createMock(JobExecutionAgentInterface::class);
        $jobExecutionAgent->expects($this->once())->method('startJobExecution')->willReturnCallback(
            function (Job $job, ?int $ownerId, string $context) use (
                &$startedJob,
                &$startedFor,
                &$startedContext
            ): JobRun {
                $startedJob = $job;
                $startedFor = $ownerId;
                $startedContext = $context;

                return $this->createJobRun();
            }
        );

        $jobRunId = $this->createService($jobExecutionAgent, $customReportConfigService)
            ->startExportJob($exportParameter, Jobs::CREATE_XLSX, $creationStep);

        $this->assertSame(self::JOB_RUN_ID, $jobRunId);
        $this->assertSame(self::USER_ID, $startedFor);
        $this->assertSame(Config::CONTEXT_STOP_ON_ERROR->value, $startedContext);

        $this->assertInstanceOf(Job::class, $startedJob);
        $this->assertSame(Jobs::CREATE_XLSX->value, $startedJob->getName());
        $this->assertCount(2, $startedJob->getSteps());

        [$collectionStep, $secondStep] = $startedJob->getSteps();

        $this->assertSame(CustomReportJobSteps::CUSTOM_REPORT_CSV_COLLECTION->value, $collectionStep->getName());
        $this->assertSame(CsvCollectionMessage::class, $collectionStep->getMessageFQCN());
        $this->assertSame(
            [StepConfig::CUSTOM_REPORT_CONFIG->value => $exportParameter],
            $collectionStep->getConfig()
        );
        $this->assertSame($creationStep, $secondStep);
    }

    public function testStartsNoJobForAReportTheUserMayNotSee(): void
    {
        $customReportConfigService = $this->createMock(CustomReportConfigServiceInterface::class);
        $customReportConfigService->method('getAllowedReport')->willThrowException(new ForbiddenException());

        $jobExecutionAgent = $this->createMock(JobExecutionAgentInterface::class);
        $jobExecutionAgent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);

        $this->createService($jobExecutionAgent, $customReportConfigService)
            ->startExportJob(new ExportParameter(name: 'secret'), Jobs::CREATE_CSV, $this->createCreationStep());
    }

    public function testStartsNoJobForAReportThatDoesNotExist(): void
    {
        $customReportConfigService = $this->createMock(CustomReportConfigServiceInterface::class);
        $customReportConfigService->method('getAllowedReport')->willThrowException(
            new NotFoundException('report', 'missing', 'name')
        );

        $jobExecutionAgent = $this->createMock(JobExecutionAgentInterface::class);
        $jobExecutionAgent->expects($this->never())->method('startJobExecution');

        $this->expectException(NotFoundException::class);

        $this->createService($jobExecutionAgent, $customReportConfigService)
            ->startExportJob(new ExportParameter(name: 'missing'), Jobs::CREATE_CSV, $this->createCreationStep());
    }

    private function createService(
        JobExecutionAgentInterface $jobExecutionAgent,
        CustomReportConfigServiceInterface $customReportConfigService
    ): ExportJobService {
        $user = new User();
        $user->setId(self::USER_ID);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        return new ExportJobService($jobExecutionAgent, $securityService, $customReportConfigService);
    }

    private function createCreationStep(): JobStep
    {
        return new JobStep(JobSteps::XLSX_CREATION->value, XlsxCreationMessage::class, '', []);
    }

    private function createJobRun(): JobRun
    {
        $jobRun = new JobRun(self::USER_ID);
        (new ReflectionProperty(JobRun::class, 'id'))->setValue($jobRun, self::JOB_RUN_ID);

        return $jobRun;
    }
}
