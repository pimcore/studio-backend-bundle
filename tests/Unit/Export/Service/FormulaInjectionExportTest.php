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
use League\Flysystem\FilesystemOperator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolver;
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
    private string $written = '';

    public function testCsvEscapesHeadersAndValues(): void
    {
        $this->export(CsvExportService::class, ['=HYPERLINK(1)', 'name'], [
            ['=1+1', '+cmd'],
            ['-2+3', '@SUM(A1)'],
        ]);

        $rows = $this->parseCsv($this->written);
        $this->assertSame(["'=HYPERLINK(1)", 'name'], $rows[0]);
        $this->assertSame(["'=1+1", "'+cmd"], $rows[1]);
        $this->assertSame(["'-2+3", "'@SUM(A1)"], $rows[2]);
    }

    public function testCsvKeepsOrdinaryAndNonStringValues(): void
    {
        $this->export(CsvExportService::class, ['id', 'name'], [
            ['foo', 'a=b'],
            [5, 1.5],
            [true, null],
        ]);

        $rows = $this->parseCsv($this->written);
        $this->assertSame(['foo', 'a=b'], $rows[1]);
        $this->assertSame(['5', '1.5'], $rows[2]);
        $this->assertSame(['1', ''], $rows[3]);
    }

    public function testCsvWithoutHeadersWritesNoHeaderRow(): void
    {
        $this->export(CsvExportService::class, ['x'], [['=1+1']], false);

        $rows = $this->parseCsv($this->written);
        $this->assertCount(1, $rows);
        $this->assertSame(["'=1+1"], $rows[0]);
    }

    public function testXlsxHasNoFormulaCells(): void
    {
        $this->export(XlsxExportService::class, ['=HYPERLINK(1)', 'name'], [
            ['=1+1', '+cmd'],
            ['-2+3', '@SUM(A1)'],
        ]);

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->written);
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        $found = 0;
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $found++;
                $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
            }
        }
        $this->assertSame(6, $found);
        $this->assertSame("'=HYPERLINK(1)", $sheet->getCell('A1')->getValue());
        $this->assertSame("'=1+1", $sheet->getCell('A2')->getValue());
    }

    public function testXlsxHandlesNonStringValues(): void
    {
        $this->export(XlsxExportService::class, ['a', 'b', 'c', 'd'], [[5, 1.5, true, null]]);

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->written);
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        $this->assertSame('a', (string) $sheet->getCell('A1')->getValue());
        $this->assertSame('d', (string) $sheet->getCell('D1')->getValue());
        $this->assertEquals(5, $sheet->getCell('A2')->getValue());
        $this->assertEquals(1.5, $sheet->getCell('B2')->getValue());
        $this->assertEquals(1, $sheet->getCell('C2')->getValue());
        $this->assertContains($sheet->getCell('D2')->getValue(), [null, '']);
    }

    private function export(string $class, array $headers, array $rows, bool $withHeaders = true): void
    {
        $this->written = '';
        $test = $this;

        $storage = $this->makeEmpty(FilesystemOperator::class, [
            'createDirectory' => static function (): void {
            },
            'write' => static function (string $path, string $contents) use ($test): void {
                $test->written = $contents;
            },
            'writeStream' => static function (string $path, $stream) use ($test): void {
                $test->written = stream_get_contents($stream);
            },
        ]);

        $available = [
            'columnConfigurationService' => $this->makeEmpty(ColumnConfigurationServiceInterface::class, [
                'getAvailableAssetColumnConfiguration' => [],
            ]),
            'storageService' => $this->makeEmpty(StorageServiceInterface::class, [
                'getTempStorage' => $storage,
            ]),
            'gridService' => $this->makeEmpty(GridServiceInterface::class, [
                'getConfigurationForExport' => new ColumnCollection([]),
                'getColumnKeys' => $headers,
            ]),
            'elementServiceResolver' => new ServiceResolver(),
            'defaultDelimiter' => ',',
        ];

        // Only pass the arguments the constructor knows (the resolver is new with the fix).
        $args = [];
        foreach ((new ReflectionClass(AbstractExportService::class))->getConstructor()->getParameters() as $param) {
            $args[$param->getName()] = $available[$param->getName()];
        }

        $service = new $class(...$args);
        $service->createExportFile(
            1,
            new GridExportData(['x'], $rows, ['type' => 'asset'], $withHeaders),
            $this->makeEmpty(UserInterface::class)
        );
    }

    private function parseCsv(string $csv): array
    {
        $rows = [];
        foreach (array_filter(explode("\n", $csv), static fn (string $l) => trim($l) !== '') as $line) {
            $rows[] = str_getcsv($line, ',', '"', '');
        }

        return $rows;
    }
}
