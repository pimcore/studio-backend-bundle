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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service\BulkImport;

use Codeception\Test\Unit;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\BulkImport\BulkImportFileService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use function file_put_contents;
use function json_decode;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;

/**
 * An uploaded bulk import file must hold a JSON object (or list): a JSON scalar is refused
 * with the same 422 as a malformed file, before anything is written to the temp storage.
 *
 * @internal
 */
final class BulkImportFileServiceTest extends Unit
{
    private string $storageDirectory;

    private Filesystem $tempStorage;

    private BulkImportFileService $service;

    protected function _before(): void
    {
        $this->storageDirectory = sys_get_temp_dir() . '/' . uniqid('bulk-import-test-', true);
        $this->tempStorage = new Filesystem(new LocalFilesystemAdapter($this->storageDirectory));

        $storageService = $this->createStub(StorageServiceInterface::class);
        $storageService->method('getTempStorage')->willReturn($this->tempStorage);

        $this->service = new BulkImportFileService($storageService);
    }

    protected function _after(): void
    {
        (new SymfonyFilesystem())->remove($this->storageDirectory);
    }

    public function testFileWithJsonScalarIsRefusedAndNotStored(): void
    {
        foreach (['"not an export"', 'null', '5', 'true'] as $content) {
            $upload = $this->createUpload($content);

            try {
                $this->service->storeFile($upload);
                $this->fail(sprintf('A file holding %s must be refused.', $content));
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(422, $exception->getStatusCode(), $content);
                $this->assertStringStartsWith('Failed to parse import data:', $exception->getMessage(), $content);
            }

            $this->assertSame([], $this->tempStorage->listContents('/')->toArray(), $content);
            $this->assertFileDoesNotExist($upload->getPathname(), $content);
        }
    }

    public function testMalformedFileIsStillRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Failed to parse import data: Syntax error');

        $this->service->storeFile($this->createUpload('{"class": ['));
    }

    public function testExportFileIsStoredAndReadBack(): void
    {
        foreach (['{"class":[{"name":"Product"}]}', '{}', '[]'] as $content) {
            $fileId = $this->service->storeFile($this->createUpload($content));

            $this->assertSame(json_decode($content, true), $this->service->readFileData($fileId), $content);
        }
    }

    public function testStoredJsonScalarIsRefusedOnRead(): void
    {
        // a file stored before uploads were checked for a JSON object
        $this->tempStorage->write('bulk-import-legacy.json', '"not an export"');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Failed to parse import data: expected a JSON object, got string');

        $this->service->readFileData('legacy');
    }

    private function createUpload(string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk-import-upload-');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'export.json', 'application/json', null, true);
    }
}
