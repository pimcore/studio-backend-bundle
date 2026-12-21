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
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\ExecutionEngine\AutomationAction\Messenger\Messages\CsvCollectionMessage;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\ExecutionEngine\Util\JobSteps as CustomReportJobSteps;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\CustomReportConfigServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\XlsxService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\AutomationAction\Messenger\Messages\XlsxCreationMessage;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\Util\JobSteps;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use ReflectionProperty;

/**
 * @internal
 */
final class XlsxServiceTest extends Unit
{
    private const int USER_ID = 7;

    private const int JOB_RUN_ID = 42;

    public function testStartsAnXlsxJobThatCollectsTheReportRowsAndCreatesTheFile(): void
    {
        $exportParameter = new ExportParameter(name: 'sales', includeHeaders: true);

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
            ->generateXlsxFile($exportParameter);

        $this->assertSame(self::JOB_RUN_ID, $jobRunId);
        $this->assertSame(self::USER_ID, $startedFor);
        $this->assertSame(Config::CONTEXT_STOP_ON_ERROR->value, $startedContext);

        // The download job of the Studio UI and the XLSX clean-up subscriber both key on this job name
        $this->assertInstanceOf(Job::class, $startedJob);
        $this->assertSame('studio_ee_job_create_xlsx', $startedJob->getName());

        [$collectionStep, $creationStep] = $startedJob->getSteps();

        $this->assertSame(CustomReportJobSteps::CUSTOM_REPORT_CSV_COLLECTION->value, $collectionStep->getName());
        $this->assertSame(CsvCollectionMessage::class, $collectionStep->getMessageFQCN());
        $this->assertSame(
            [StepConfig::CUSTOM_REPORT_CONFIG->value => $exportParameter],
            $collectionStep->getConfig()
        );

        // The header row, when wanted, is the first stored row, the file must not add column headers of its own
        $this->assertSame(JobSteps::XLSX_CREATION->value, $creationStep->getName());
        $this->assertSame(XlsxCreationMessage::class, $creationStep->getMessageFQCN());
        $this->assertSame([StepConfig::CONFIG_CONFIGURATION->value => []], $creationStep->getConfig());
        $this->assertCount(2, $startedJob->getSteps());
    }

    public function testStartsNoJobForAReportTheUserMayNotSee(): void
    {
        $customReportConfigService = $this->createMock(CustomReportConfigServiceInterface::class);
        $customReportConfigService->method('getAllowedReport')->willThrowException(new ForbiddenException());

        $jobExecutionAgent = $this->createMock(JobExecutionAgentInterface::class);
        $jobExecutionAgent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);

        $this->createService($jobExecutionAgent, $customReportConfigService)
            ->generateXlsxFile(new ExportParameter(name: 'secret'));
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
            ->generateXlsxFile(new ExportParameter(name: 'missing'));
    }

    private function createService(
        JobExecutionAgentInterface $jobExecutionAgent,
        CustomReportConfigServiceInterface $customReportConfigService
    ): XlsxService {
        $user = new User();
        $user->setId(self::USER_ID);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        return new XlsxService($jobExecutionAgent, $securityService, $customReportConfigService);
    }

    private function createJobRun(): JobRun
    {
        $jobRun = new JobRun(self::USER_ID);
        (new ReflectionProperty(JobRun::class, 'id'))->setValue($jobRun, self::JOB_RUN_ID);

        return $jobRun;
    }
}
