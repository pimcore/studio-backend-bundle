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
use League\Csv\EscapeFormula;
use League\Flysystem\FilesystemOperator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Export\Model\GridExportData;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\AbstractExportService;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\CsvExportService;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\XlsxExportService;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Model\UserInterface;
use ReflectionClass;

/**
 * @internal
 */
final class FormulaInjectionExportTest extends Unit
{
    private ?string $written = null;

    public function testCsvEscapesFormulaValuesAndHeaders(): void
    {
        $service = $this->build(CsvExportService::class, ['=HEAD', 'ok']);
        $service->createExportFile(1, $this->exportData(), $this->createMock(UserInterface::class), ',');

        $rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\r", '', (string)$this->written))));
        $this->assertSame(["'=HEAD", 'ok'], $rows[0]);
        $this->assertSame(["'=1+1", "'+cmd", "'-2+3", "'@SUM(A1)", 'plain'], $rows[1]);
    }

    public function testCsvKeepsOrdinaryAndNonStringValues(): void
    {
        $service = $this->build(CsvExportService::class, []);
        $data = new GridExportData([], [[5, 1.5, null, 'a,b "q"', 'x']], ['type' => 'object', 'classId' => 'x'], false);
        $service->createExportFile(1, $data, $this->createMock(UserInterface::class), ',');

        $rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\r", '', (string)$this->written))));
        $this->assertSame(['5', '1.5', '', 'a,b "q"', 'x'], $rows[0]);
    }

    public function testXlsxWithoutHeadersStartsWithTheData(): void
    {
        $service = $this->build(XlsxExportService::class, []);
        $data = new GridExportData([], [['first', 'row']], ['type' => 'object', 'classId' => 'x'], false);
        $service->createExportFile(1, $data, $this->createMock(UserInterface::class), ',');

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->written);
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        $this->assertSame('first', $sheet->getCell('A1')->getValue());
        $this->assertSame(1, $sheet->getHighestRow());
    }

    public function testXlsxHasNoFormulaCells(): void
    {
        $service = $this->build(XlsxExportService::class, ['=HEAD']);
        $data = new GridExportData(
            ['a'],
            [['=HYPERLINK("x","y")', 'plain', '+1']],
            ['type' => 'object', 'classId' => 'x'],
            true
        );
        $service->createExportFile(1, $data, $this->createMock(UserInterface::class), ',');

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->written);
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        foreach (['A1', 'A2', 'C2'] as $coordinate) {
            $this->assertNotSame(DataType::TYPE_FORMULA, $sheet->getCell($coordinate)->getDataType(), $coordinate);
        }
        $this->assertSame("'=HEAD", $sheet->getCell('A1')->getValue());
        $this->assertSame('\'=HYPERLINK("x","y")', $sheet->getCell('A2')->getValue());
        $this->assertSame('plain', $sheet->getCell('B2')->getValue());
    }

    private function exportData(): GridExportData
    {
        return new GridExportData(
            ['a'],
            [['=1+1', '+cmd', '-2+3', '@SUM(A1)', 'plain']],
            ['type' => 'object', 'classId' => 'x'],
            true
        );
    }

    private function build(string $class, array $headers): AbstractExportService
    {
        $grid = $this->createMock(GridServiceInterface::class);
        $grid->method('getConfigurationForExport')->willReturn(new ColumnCollection([]));
        $grid->method('getColumnKeys')->willReturn($headers);

        $columns = $this->createMock(ColumnConfigurationServiceInterface::class);
        $columns->method('getAvailableDataObjectColumnConfiguration')->willReturn([]);

        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('write')->willReturnCallback(function (string $path, string $contents): void {
            $this->written = $contents;
        });
        $storage->method('writeStream')->willReturnCallback(function (string $path, $stream): void {
            $this->written = stream_get_contents($stream);
        });
        $storageService = $this->createMock(StorageServiceInterface::class);
        $storageService->method('getTempStorage')->willReturn($storage);

        $resolver = $this->createMock(ServiceResolverInterface::class);
        $formatter = new EscapeFormula("'", ['=', '-', '+', '@']);
        $resolver->method('escapeCsvRecord')->willReturnCallback(
            static fn (array $row): array => $formatter->escapeRecord($row)
        );

        $available = [
            ColumnConfigurationServiceInterface::class => $columns,
            StorageServiceInterface::class => $storageService,
            GridServiceInterface::class => $grid,
            ServiceResolverInterface::class => $resolver,
        ];

        $args = [];
        foreach ((new ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
            $type = (string)$parameter->getType();
            $args[] = $available[$type] ?? ',';
        }

        return new $class(...$args);
    }
}
