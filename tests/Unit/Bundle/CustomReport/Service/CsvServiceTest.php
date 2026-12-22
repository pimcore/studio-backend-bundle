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
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\CsvService;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\ExportJobServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\AutomationAction\Messenger\Messages\CsvCreationMessage;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\Util\JobSteps;

/**
 * @internal
 */
final class CsvServiceTest extends Unit
{
    public function testStartsACsvJobWhoseFileUsesTheRequestedDelimiter(): void
    {
        $exportParameter = new ExportParameter(name: 'sales', delimiter: ',');

        $exportJobService = $this->createMock(ExportJobServiceInterface::class);
        $exportJobService->expects($this->once())->method('startExportJob')->with(
            $exportParameter,
            Jobs::CREATE_CSV,
            $this->callback(static function (JobStep $creationStep): bool {
                return $creationStep->getName() === JobSteps::CSV_CREATION->value
                    && $creationStep->getMessageFQCN() === CsvCreationMessage::class
                    && $creationStep->getConfig() === [
                        StepConfig::CONFIG_CONFIGURATION->value => [StepConfig::SETTINGS_DELIMITER->value => ','],
                    ];
            })
        )->willReturn(42);

        $this->assertSame(42, (new CsvService($exportJobService))->generateCsvFile($exportParameter));
    }
}
