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

namespace Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service;

use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\AutomationAction\Messenger\Messages\XlsxCreationMessage;
use Pimcore\Bundle\StudioBackendBundle\Export\ExecutionEngine\Util\JobSteps;

/**
 * @internal
 */
final readonly class XlsxService implements XlsxServiceInterface
{
    public function __construct(
        private ExportJobServiceInterface $exportJobService
    ) {
    }

    public function generateXlsxFile(ExportParameter $exportParameter): int
    {
        // The collected rows already start with the header row, when wanted: no header setting for the file
        return $this->exportJobService->startExportJob(
            $exportParameter,
            Jobs::CREATE_XLSX,
            new JobStep(
                JobSteps::XLSX_CREATION->value,
                XlsxCreationMessage::class,
                '',
                [StepConfig::CONFIG_CONFIGURATION->value => []]
            )
        );
    }
}
