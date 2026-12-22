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
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\ExportJobServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\XlsxService;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\AutomationAction\Messenger\Messages\XlsxCreationMessage;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\Util\JobSteps;

/**
 * @internal
 */
final class XlsxServiceTest extends Unit
{
    public function testStartsAnXlsxJobWhoseFileAddsNoColumnHeadersOfItsOwn(): void
    {
        $exportParameter = new ExportParameter(name: 'sales', includeHeaders: true);

        $exportJobService = $this->createMock(ExportJobServiceInterface::class);
        $exportJobService->expects($this->once())->method('startExportJob')->with(
            $exportParameter,
            // The download job of the Studio UI and the XLSX clean-up subscriber both key on this job
            Jobs::CREATE_XLSX,
            $this->callback(static function (JobStep $creationStep): bool {
                return $creationStep->getName() === JobSteps::XLSX_CREATION->value
                    && $creationStep->getMessageFQCN() === XlsxCreationMessage::class
                    && $creationStep->getConfig() === [StepConfig::CONFIG_CONFIGURATION->value => []];
            })
        )->willReturn(42);

        $this->assertSame(42, (new XlsxService($exportJobService))->generateXlsxFile($exportParameter));
    }
}
