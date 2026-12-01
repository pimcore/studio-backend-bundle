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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Export\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Export\MappedParameter\ExportFolderParameter;
use Pimcore\Bundle\StudioBackendBundle\Export\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\ExecutionEngine\ExportService;
use Pimcore\Bundle\StudioBackendBundle\Export\Util\Constant\ExportFormat;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use ReflectionProperty;
use function in_array;

/**
 * @internal
 */
final class ExportServiceTest extends Unit
{
    private const int JOB_RUN_ID = 77;

    private const int USER_ID = 5;

    public function testElementExportIsDeniedWithoutTheModulePermission(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('assets');
        $this->createService($agent, $this->createUser([]))->generateExportFileForElements(
            new ExportParameter(['a'], null, ['k' => 'v'], [1], 'asset'),
            ExportFormat::CSV->value
        );
    }

    public function testElementExportIsDeniedForAnObjectWhenOnlyAssetsAreAllowed(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('objects');
        $this->createService($agent, $this->createUser(['assets']))->generateExportFileForElements(
            new ExportParameter(['a'], null, ['k' => 'v'], [1], 'data-object', 'CAR'),
            ExportFormat::XLSX->value
        );
    }

    public function testElementExportStartsTheJobWithTheModulePermission(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->once())->method('startJobExecution')
            ->with($this->anything(), self::USER_ID)
            ->willReturn($this->createJobRun());

        $jobRunId = $this->createService($agent, $this->createUser(['assets']))->generateExportFileForElements(
            new ExportParameter(['a'], null, ['k' => 'v'], [1], 'asset'),
            ExportFormat::CSV->value
        );

        $this->assertSame(self::JOB_RUN_ID, $jobRunId);
    }

    public function testElementExportChecksTheGivenUserNotTheCurrentOne(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->never())->method('startJobExecution');

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->never())->method('getCurrentUser');

        $this->expectException(ForbiddenException::class);
        (new ExportService($agent, $securityService))->generateExportFileForElements(
            new ExportParameter(['a'], null, ['k' => 'v'], [1], 'asset'),
            ExportFormat::CSV->value,
            $this->createUser([])
        );
    }

    public function testFolderExportOfObjectsDoesNotNeedTheAssetsPermission(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->once())->method('startJobExecution')->willReturn($this->createJobRun());

        $jobRunId = $this->createService($agent, $this->createUser(['objects']))->generateExportFileForFolders(
            3,
            new ExportFolderParameter(['a'], null, ['k' => 'v'], 'data-object', 'CAR'),
            ExportFormat::CSV->value
        );

        $this->assertSame(self::JOB_RUN_ID, $jobRunId);
    }

    public function testFolderExportOfObjectsIsDeniedWithoutTheObjectsPermission(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('objects');
        $this->createService($agent, $this->createUser(['assets']))->generateExportFileForFolders(
            3,
            new ExportFolderParameter(['a'], null, ['k' => 'v'], 'data-object', 'CAR'),
            ExportFormat::CSV->value
        );
    }

    public function testFolderExportOfAssetsIsDeniedWithoutTheAssetsPermission(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->never())->method('startJobExecution');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('assets');
        $this->createService($agent, $this->createUser(['objects']))->generateExportFileForFolders(
            3,
            new ExportFolderParameter(['a'], null, ['k' => 'v'], 'asset'),
            ExportFormat::XLSX->value
        );
    }

    /**
     * @param array<string> $permissions
     */
    private function createUser(array $permissions): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $user->method('isAllowed')->willReturnCallback(
            static fn (string $permission): bool => in_array($permission, $permissions, true)
        );

        return $user;
    }

    private function createService(JobExecutionAgentInterface $agent, UserInterface $user): ExportService
    {
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        return new ExportService($agent, $securityService);
    }

    private function createJobRun(): JobRun
    {
        $jobRun = new JobRun(self::USER_ID);
        (new ReflectionProperty(JobRun::class, 'id'))->setValue($jobRun, self::JOB_RUN_ID);

        return $jobRun;
    }
}
