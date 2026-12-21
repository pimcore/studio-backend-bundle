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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Bundle\CustomReport\Controller\Export\Xlsx;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Controller\Export\Xlsx\ExportController;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\MappedParameter\ExportParameter;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\XlsxServiceInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
final class ExportControllerTest extends Unit
{
    public function testRespondsWithTheCreatedJobRunAsDocumented(): void
    {
        $exportParameter = new ExportParameter(name: 'sales', includeHeaders: true);

        $xlsxService = $this->createMock(XlsxServiceInterface::class);
        $xlsxService->expects($this->once())->method('generateXlsxFile')->with($exportParameter)->willReturn(42);

        $response = (new ExportController(new Serializer([], [new JsonEncoder()]), $xlsxService))
            ->exportXlsx($exportParameter);

        // The OpenAPI document declares 201 with {jobRunId}, the generated Studio UI client relies on that shape
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('{"jobRunId":42}', $response->getContent());
    }
}
