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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Asset\Service\ExecutionEngine;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine\ZipArchiveExtractor;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\UploadLimits;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/**
 * @internal
 */
final class ZipArchiveExtractorTest extends Unit
{
    private const FILE_NAME = 'folder/file.txt';

    private string $workDir = '';

    protected function _before(): void
    {
        $this->workDir = sys_get_temp_dir() . '/zip_extractor_' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/target', 0777, true);
    }

    protected function _after(): void
    {
        (new Filesystem())->remove($this->workDir);
    }

    public function testExtractsFilesAndFolders(): void
    {
        $archive = $this->createArchive([
            'folder/' => null,
            self::FILE_NAME => 'content',
            'top.txt' => 'top',
            '__MACOSX/folder/._file.txt' => 'meta',
        ]);

        $files = $this->createExtractor()->extract($archive, $this->getTarget());

        $this->assertSame(['folder/', self::FILE_NAME, 'top.txt'], array_column($files, 'path'));
        $this->assertSame(['folder', 'file.txt', 'top.txt'], array_column($files, 'name'));
        $this->assertSame(['folder', 'asset', 'asset'], array_column($files, 'type'));
        $this->assertSame($this->getTarget() . '/' . self::FILE_NAME, $files[1]['sourcePath']);
        $this->assertSame('content', file_get_contents($files[1]['sourcePath']));
        $this->assertFileDoesNotExist($this->getTarget() . '/__MACOSX');
    }

    public function testExtractsFileWithoutFolderEntry(): void
    {
        $archive = $this->createArchive(['a/b/c.txt' => 'deep']);

        $files = $this->createExtractor()->extract($archive, $this->getTarget());

        $this->assertSame('deep', file_get_contents($files[0]['sourcePath']));
    }

    public function testEmptyArchiveIsRejected(): void
    {
        $path = $this->workDir . '/empty.zip';
        // end of central directory record of an archive without entries
        file_put_contents($path, "PK\x05\x06" . str_repeat("\0", 18));
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($path));

        $this->expectException(EnvironmentException::class);
        $this->expectExceptionMessage('contains no files');

        $this->createExtractor()->extract($archive, $this->getTarget());
    }

    public function testTooManyEntriesAreRejectedBeforeExtracting(): void
    {
        $archive = $this->createArchive(['a.txt' => 'a', 'b.txt' => 'b', 'c.txt' => 'c']);

        try {
            $this->createExtractor([UploadLimits::MAX_ZIP_ENTRIES->value => 2])
                ->extract($archive, $this->getTarget());
            $this->fail('The entry limit was not applied.');
        } catch (EnvironmentException $exception) {
            $this->assertStringContainsString('too many entries', $exception->getMessage());
        }

        $this->assertSame([], glob($this->getTarget() . '/*'));
    }

    public function testEntriesAtTheLimitAreExtracted(): void
    {
        $archive = $this->createArchive(['a.txt' => 'a', 'b.txt' => 'b']);

        $files = $this->createExtractor([UploadLimits::MAX_ZIP_ENTRIES->value => 2])
            ->extract($archive, $this->getTarget());

        $this->assertCount(2, $files);
    }

    public function testExtractedSizeAboveTheLimitIsRejectedBeforeExtracting(): void
    {
        $archive = $this->createArchive(['a.txt' => str_repeat('a', 600), 'b.txt' => str_repeat('b', 600)]);

        try {
            $this->createExtractor([UploadLimits::MAX_ZIP_EXTRACTED_SIZE->value => 1000])
                ->extract($archive, $this->getTarget());
            $this->fail('The size limit was not applied.');
        } catch (MaxFileSizeExceededException $exception) {
            $this->assertStringContainsString('1000 bytes', $exception->getMessage());
        }

        $this->assertSame([], glob($this->getTarget() . '/*'));
    }

    public function testExtractedSizeAtTheLimitIsExtracted(): void
    {
        $archive = $this->createArchive(['a.txt' => str_repeat('a', 500), 'b.txt' => str_repeat('b', 500)]);

        $files = $this->createExtractor([UploadLimits::MAX_ZIP_EXTRACTED_SIZE->value => 1000])
            ->extract($archive, $this->getTarget());

        $this->assertCount(2, $files);
    }

    public function testHighCompressionRatioIsRejectedBeforeExtracting(): void
    {
        // a sparse file of 101 MiB compresses to about 100 KiB
        $source = $this->workDir . '/sparse.bin';
        $handle = fopen($source, 'wb');
        ftruncate($handle, 101 * 1024 * 1024);
        fclose($handle);
        $archive = new ZipArchive();
        $archive->open($this->workDir . '/ratio.zip', ZipArchive::CREATE);
        $archive->addFile($source, 'sparse.bin');
        $archive->close();
        $archive->open($this->workDir . '/ratio.zip');

        try {
            $this->createExtractor()->extract($archive, $this->getTarget());
            $this->fail('The compression ratio limit was not applied.');
        } catch (EnvironmentException $exception) {
            $this->assertStringContainsString('compression ratio', $exception->getMessage());
        }

        $this->assertSame([], glob($this->getTarget() . '/*'));
    }

    public function testSmallArchiveWithHighRatioIsExtracted(): void
    {
        $archive = $this->createArchive(['zeros.txt' => str_repeat('0', 100000)]);

        $files = $this->createExtractor([UploadLimits::MAX_ZIP_COMPRESSION_RATIO->value => 2])
            ->extract($archive, $this->getTarget());

        $this->assertCount(1, $files);
    }

    public function testForgedEntrySizeCannotExceedTheLimit(): void
    {
        // 3 MiB of zeros, the sizes in the headers are changed to 100 bytes
        $path = $this->workDir . '/forged.zip';
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE);
        $archive->addFromString('big.bin', str_repeat("\0", 3 * 1024 * 1024));
        $archive->close();
        $this->forgeUncompressedSize($path, 100);
        $archive->open($path);
        $this->assertSame(100, $archive->statIndex(0)['size']);

        try {
            $this->createExtractor([UploadLimits::MAX_ZIP_EXTRACTED_SIZE->value => 1024 * 1024])
                ->extract($archive, $this->getTarget());
            $this->fail('The forged entry was extracted.');
        } catch (EnvironmentException|MaxFileSizeExceededException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLessThanOrEqual(2 * 1024 * 1024, filesize($this->getTarget() . '/big.bin'));
    }

    public function testEntryOutsideTheTargetIsRejected(): void
    {
        $archive = $this->createArchive(['../outside.txt' => 'x']);

        $this->expectException(EnvironmentException::class);

        try {
            $this->createExtractor()->extract($archive, $this->getTarget());
        } finally {
            $this->assertFileDoesNotExist($this->workDir . '/outside.txt');
        }
    }

    public function testAbsoluteEntryIsRejected(): void
    {
        $archive = $this->createArchive(['/abs.txt' => 'x']);

        $this->expectException(EnvironmentException::class);

        $this->createExtractor()->extract($archive, $this->getTarget());
    }

    private function getTarget(): string
    {
        return $this->workDir . '/target';
    }

    private function createExtractor(array $limits = []): ZipArchiveExtractor
    {
        $uploadService = $this->makeEmpty(UploadServiceInterface::class, [
            'sanitizeFileToUpload' => static fn (string $name): ?string => str_starts_with($name, '__MACOSX/')
                ? null
                : $name,
        ]);

        return new ZipArchiveExtractor($uploadService, $limits);
    }

    /**
     * @param array<string, string|null> $entries a null content creates a folder
     */
    private function createArchive(array $entries): ZipArchive
    {
        $path = $this->workDir . '/' . bin2hex(random_bytes(4)) . '.zip';
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $content === null ? $archive->addEmptyDir(rtrim($name, '/')) : $archive->addFromString($name, $content);
        }
        $archive->close();
        $archive->open($path);

        return $archive;
    }

    private function forgeUncompressedSize(string $path, int $size): void
    {
        $data = file_get_contents($path);
        $packed = pack('V', $size);
        // uncompressed size: offset 22 in the local file header, offset 24 in the central directory header
        $data = substr_replace($data, $packed, strpos($data, "PK\x03\x04") + 22, 4);
        $data = substr_replace($data, $packed, strpos($data, "PK\x01\x02") + 24, 4);
        file_put_contents($path, $data);
    }
}
