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

namespace Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine;

use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\UploadLimits;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use ZipArchive;
use function dirname;
use function in_array;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class ZipArchiveExtractor implements ZipArchiveExtractorInterface
{
    /**
     * The compression ratio is only checked above this total size, tiny archives of repetitive content compress well.
     */
    private const RATIO_CHECK_MIN_SIZE = 100 * 1024 * 1024;

    private const COPY_CHUNK_SIZE = 1024 * 1024;

    private const EXTRACT_FAILED = 'Failed to extract zip archive.';

    private const READ_FAILED = 'Failed to read the entries of the zip archive.';

    private const SIZE_EXCEEDED = 'The extracted size of the zip archive exceeds the maximum size of %s bytes.';

    public function __construct(
        private UploadServiceInterface $uploadService,
        private array $uploadLimits = [],
    ) {
    }

    public function extract(ZipArchive $archive, string $targetPath): array
    {
        $entryCount = $archive->count();
        if ($entryCount === 0) {
            throw new EnvironmentException('The zip archive contains no files.');
        }

        $this->validateArchiveLimits($archive, $entryCount);

        $files = [];
        $remainingSize = $this->getLimit(UploadLimits::MAX_ZIP_EXTRACTED_SIZE);
        for ($i = 0; $i < $entryCount; $i++) {
            $entryName = $archive->getNameIndex($i);
            if ($entryName === false) {
                throw new EnvironmentException(self::READ_FAILED);
            }

            $path = $this->uploadService->sanitizeFileToUpload($entryName);
            if ($path === null) {
                continue;
            }

            $sourcePath = $this->resolveSourcePath($targetPath, $path);
            if (str_ends_with($path, '/')) {
                $this->createDirectory($sourcePath);
            } else {
                $remainingSize -= $this->extractEntry($archive, $entryName, $sourcePath, $remainingSize);
            }

            $files[] = [
                'name' => basename($path),
                'path' => $path,
                'sourcePath' => $sourcePath,
                'type' => is_dir($sourcePath) ? ElementTypes::TYPE_FOLDER : ElementTypes::TYPE_ASSET,
            ];
        }

        return $files;
    }

    /**
     * Checks the sizes the central directory announces, extractEntry() additionally bounds the bytes really written.
     */
    private function validateArchiveLimits(ZipArchive $archive, int $entryCount): void
    {
        $entryLimit = $this->getLimit(UploadLimits::MAX_ZIP_ENTRIES);
        if ($entryCount > $entryLimit) {
            throw new EnvironmentException(
                sprintf('The zip archive contains too many entries. The maximum amount is %d.', $entryLimit)
            );
        }

        $totalSize = 0;
        $totalCompressedSize = 0;
        for ($i = 0; $i < $entryCount; $i++) {
            $stat = $archive->statIndex($i);
            if ($stat === false) {
                throw new EnvironmentException(self::READ_FAILED);
            }
            $totalSize += $stat['size'];
            $totalCompressedSize += $stat['comp_size'];
        }

        $sizeLimit = $this->getLimit(UploadLimits::MAX_ZIP_EXTRACTED_SIZE);
        if ($totalSize > $sizeLimit) {
            throw new MaxFileSizeExceededException(
                $sizeLimit,
                self::SIZE_EXCEEDED
            );
        }

        $ratioLimit = $this->getLimit(UploadLimits::MAX_ZIP_COMPRESSION_RATIO);
        if ($totalSize > self::RATIO_CHECK_MIN_SIZE && $totalSize > $ratioLimit * max(1, $totalCompressedSize)) {
            throw new EnvironmentException(
                sprintf('The compression ratio of the zip archive exceeds the maximum of %d.', $ratioLimit)
            );
        }
    }

    /**
     * Copies the entry stream by stream and stops at the budget, whatever size the entry announces.
     *
     * @return int The number of bytes written
     */
    private function extractEntry(ZipArchive $archive, string $entryName, string $sourcePath, int $budget): int
    {
        $this->createDirectory(dirname($sourcePath));
        $source = $archive->getStream($entryName);
        $target = $source === false ? false : @fopen($sourcePath, 'wb');
        if ($source === false || $target === false) {
            if ($source !== false) {
                fclose($source);
            }

            throw new EnvironmentException(self::EXTRACT_FAILED);
        }

        $written = 0;

        try {
            while (!feof($source)) {
                $chunk = fread($source, self::COPY_CHUNK_SIZE);
                if ($chunk === false) {
                    throw new EnvironmentException(self::EXTRACT_FAILED);
                }

                $written += strlen($chunk);
                if ($written > $budget) {
                    throw new MaxFileSizeExceededException(
                        $this->getLimit(UploadLimits::MAX_ZIP_EXTRACTED_SIZE),
                        self::SIZE_EXCEEDED
                    );
                }

                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new EnvironmentException(self::EXTRACT_FAILED);
                }
            }
        } finally {
            fclose($source);
            fclose($target);
        }

        return $written;
    }

    private function resolveSourcePath(string $targetPath, string $path): string
    {
        if ($path === '' || $path[0] === '/' || str_contains($path, "\0")
            || in_array('..', explode('/', $path), true)) {
            throw new EnvironmentException('The zip archive contains an entry with an invalid path.');
        }

        return $targetPath . '/' . $path;
    }

    private function createDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new EnvironmentException(self::EXTRACT_FAILED);
        }
    }

    private function getLimit(UploadLimits $limit): int
    {
        return $this->uploadLimits[$limit->value] ?? $limit->defaultValue();
    }
}
