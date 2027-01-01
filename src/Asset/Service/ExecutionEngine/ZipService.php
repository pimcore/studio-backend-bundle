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

use League\Flysystem\FilesystemException;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\AssetSearchException;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\StudioBackendBundle\Asset\ExecutionEngine\AutomationAction\Messenger\Messages\ZipDownloadMessage;
use Pimcore\Bundle\StudioBackendBundle\Asset\ExecutionEngine\AutomationAction\Messenger\Messages\ZipUploadMessage;
use Pimcore\Bundle\StudioBackendBundle\Asset\ExecutionEngine\Util\JobSteps;
use Pimcore\Bundle\StudioBackendBundle\Asset\MappedParameter\ExportAssetFileParameter;
use Pimcore\Bundle\StudioBackendBundle\Asset\MappedParameter\ExportFolderFileParameter;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Grid\GridSearchInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\AssetSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\EnvironmentVariables;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\Grid\MappedParameter\GridParameter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\DownloadDefaults;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\DownloadLimits;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\TempFilePathTrait;
use Pimcore\Model\Asset;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;
use function bin2hex;
use function count;
use function dirname;
use function is_resource;
use function random_bytes;
use function sprintf;

/**
 * @internal
 */
final readonly class ZipService implements ZipServiceInterface
{
    use TempFilePathTrait;

    public function __construct(
        private AssetSearchServiceInterface $assetSearchService,
        private JobExecutionAgentInterface $jobExecutionAgent,
        private SecurityServiceInterface $securityService,
        private StorageServiceInterface $storageService,
        private UploadServiceInterface $uploadService,
        private GridSearchInterface $gridSearch,
        private array $downloadLimits,
    ) {
    }

    public function addFile(ZipArchive $archive, Asset $asset, string $basePath = '/'): bool
    {
        $localFile = $asset->getLocalFile();
        // Only valid after the stream was read: core substitutes an empty stream when the binary is unreadable
        if ($asset->isStreamPlaceholder()) {
            return false;
        }

        $added = $archive->addFile(
            $localFile,
            ltrim(
                preg_replace(
                    '@^' . preg_quote($basePath, '@') . '@i',
                    '',
                    $asset->getRealFullPath()
                ),
                '/'
            )
        );

        if (!$added) {
            throw new EnvironmentException(
                sprintf('Failed to add asset %d to the zip archive.', $asset->getId())
            );
        }

        return true;
    }

    public function extractArchiveFiles(
        ZipArchive $archive,
        string $targetPath
    ): array {
        $files = [];
        $fileCount = $archive->count();
        if (!$archive->extractTo($targetPath)) {
            throw new EnvironmentException('Failed to extract zip archive.');
        }

        foreach (range(0, $fileCount - 1) as $i) {
            $path = $this->uploadService->sanitizeFileToUpload($archive->getNameIndex($i));
            if ($path !== null) {
                $sourcePath = $targetPath . '/' . $path;
                $files[] = [
                    'name' => basename($path),
                    'path' => $path,
                    'sourcePath' => $sourcePath,
                    'type' => is_dir($sourcePath) ? ElementTypes::TYPE_FOLDER : ElementTypes::TYPE_ASSET,
                ];
            }
        }

        return $files;
    }

    /**
     * @throws EnvironmentException|ForbiddenException|NotFoundException
     */
    public function uploadZipAssets(
        UserInterface $user,
        UploadedFile $zipArchive,
        int $parentId
    ): int {
        $this->uploadService->validateParent($user, $parentId);
        // A random part per upload keeps the temp folder of concurrent uploads to the same parent apart
        $archiveId = $parentId . '-' . bin2hex(random_bytes(16));
        $this->copyZipFileToFlysystem(
            $archiveId,
            self::UPLOAD_ZIP_FOLDER_NAME,
            self::UPLOAD_ZIP_FILE_NAME,
            $zipArchive->getRealPath(),
        );

        $job = new Job(
            name: Jobs::ZIP_FILE_UPLOAD->value,
            steps: [
                new JobStep(JobSteps::ZIP_UPLOADING->value, ZipUploadMessage::class, '', []),
            ],
            selectedElements: [new ElementDescriptor(
                $archiveId,
                $parentId
            )],
            environmentData: [
                EnvironmentVariables::PARENT_ID->value => $parentId,
            ]
        );
        $jobRun = $this->jobExecutionAgent->startJobExecution(
            $job,
            $user->getId(),
            Config::CONTEXT_CONTINUE_ON_ERROR->value
        );

        return $jobRun->getId();
    }

    /**
     * @throws EnvironmentException|MaxFileSizeExceededException
     */
    public function generateZipFileForAssets(ExportAssetFileParameter $parameter): int
    {
        $this->validateDownloadItems($parameter->getAssets());

        $parentId = $parameter->getParentId();
        if ($parentId === 1) {
            return $this->createJobRunAndStartExecution(
                $parameter->getAssets(),
                '/',
                DownloadDefaults::DEFAULT_ZIP_FILENAME->value
            );
        }

        $parentAsset = $this->assetSearchService->getAssetById($parentId);
        $basePath = $parentAsset->getFullPath();
        $folderName = basename($basePath);
        $downloadFilename = ($folderName !== '' ? $folderName : DownloadDefaults::DEFAULT_FOLDER_NAME->value)
            . DownloadDefaults::ZIP_EXTENSION->value;

        return $this->createJobRunAndStartExecution($parameter->getAssets(), $basePath, $downloadFilename);
    }

    /**
     * {@inheritdoc}
     */
    public function generateZipFileForFolders(ExportFolderFileParameter $parameter): int
    {
        $folders = $parameter->getFolders();
        $folderPaths = [];

        $assets = [];
        foreach ($folders as $folder) {
            $folderAsset = $this->assetSearchService->getAssetById($folder->getId());
            $folderPaths[] = $folderAsset->getFullPath();

            $ids = $this->gridSearch->searchElementIdsForUser(
                ElementTypes::TYPE_ASSET,
                new GridParameter(
                    $folder->getId(),
                    [],
                    $parameter->getFilters()
                ),
                $this->securityService->getCurrentUser()
            );

            $assets = [...$assets, ...$ids];
            $this->validateDownloadItems($assets);
        }

        $basePath = $this->resolveCommonBasePath($folderPaths);
        $downloadFilename = $this->resolveDownloadFilename($folderPaths);

        return $this->createJobRunAndStartExecution($assets, $basePath, $downloadFilename);
    }

    /**
     * @throws EnvironmentException
     */
    public function createLocalArchive(
        string $localPath,
        bool $create = false
    ): ZipArchive {
        $archive = new ZipArchive();
        $flags = $create ? ZipArchive::CREATE : 0;
        $state = $archive->open($localPath, $flags);

        if ($state !== true) {
            throw new EnvironmentException(
                sprintf(
                    'Failed to %s zip archive at %s.',
                    $create ? 'create' : 'open',
                    $localPath
                )
            );
        }

        return $archive;
    }

    /**
     * @throws EnvironmentException
     */
    public function copyZipFileToFlysystem(
        string $id,
        string $folderName,
        string $archiveName,
        string $localPath
    ): void {
        $storage = $this->storageService->getTempStorage();
        $archiveFileName = $this->getTempFileName($id, $archiveName);
        if (!is_file($localPath)) {
            throw new EnvironmentException(
                sprintf(
                    'The zip archive %s could not be found at %s.',
                    $archiveFileName,
                    $localPath
                )
            );
        }

        $stream = null;

        try {
            $folderName = $this->getTempFilePath($id, $folderName);
            $storage->createDirectory($folderName);
            $stream = fopen($localPath, 'rb');
            $storage->writeStream(
                $folderName . '/' . $archiveFileName,
                $stream
            );
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($localPath);
        } catch (FilesystemException) {
            throw new EnvironmentException(
                sprintf(
                    'Failed to copy zip archive %s to Flysystem.',
                    $archiveFileName
                )
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @throws EnvironmentException
     */
    public function downloadZipFileFromFlysystem(
        string $id,
        string $folderName,
        string $archiveName,
        string $localPath
    ): ZipArchive {
        $storage = $this->storageService->getTempStorage();
        $archiveFileName = $this->getTempFileName($id, $archiveName);

        try {
            $folderName = $this->getTempFileName($id, $folderName);
            $stream = $storage->readStream($folderName . '/' . $archiveFileName);
            $localArchive = fopen($localPath . '/' . $archiveFileName, 'wb');
            stream_copy_to_stream($stream, $localArchive);
            fclose($stream);
            fclose($localArchive);
            $storage->delete($folderName . '/' . $archiveFileName);
        } catch (FilesystemException) {
            throw new EnvironmentException(
                sprintf(
                    'Failed to get zip archive %s from Flysystem.',
                    $archiveFileName
                )
            );
        }

        return $this->createLocalArchive($localPath . '/' . $archiveFileName);
    }

    /**
     * @throws EnvironmentException|MaxFileSizeExceededException
     */
    private function validateDownloadItems(array $items): void
    {
        if (count($items) > $this->downloadLimits[DownloadLimits::MAX_ZIP_FILE_AMOUNT->value]) {
            throw new EnvironmentException(
                sprintf(
                    'Too many assets selected. Maximum amount of assets, which can be processed at once is %s',
                    $this->downloadLimits[DownloadLimits::MAX_ZIP_FILE_AMOUNT->value]
                )
            );
        }

        try {
            $totalFileSize = $this->assetSearchService->getTotalFileSizeByIds($items);
        } catch (AssetSearchException) {
            throw new EnvironmentException('One or more selected assets could not be found.');
        }

        if ($totalFileSize > $this->downloadLimits[DownloadLimits::MAX_ZIP_FILE_SIZE->value]) {
            throw new MaxFileSizeExceededException(
                $this->downloadLimits[DownloadLimits::MAX_ZIP_FILE_SIZE->value],
                'The total size of the selected assets exceeds the maximum size of %s bytes.'
            );
        }
    }

    private function createJobRunAndStartExecution(
        array $assets,
        string $basePath = '/',
        ?string $downloadFilename = null,
    ): int {
        $job = new Job(
            name: Jobs::CREATE_ZIP->value,
            steps: [
                new JobStep(
                    JobSteps::ZIP_CREATION->value,
                    ZipDownloadMessage::class,
                    '',
                    [
                        self::ASSETS_TO_ZIP => $assets,
                        self::ZIP_BASE_PATH => $basePath,
                    ]
                ),
            ],
            environmentData: [
                self::ZIP_DOWNLOAD_FILENAME => $downloadFilename ?? DownloadDefaults::DEFAULT_ZIP_FILENAME->value,
            ],
        );

        $jobRun = $this->jobExecutionAgent->startJobExecution(
            $job,
            $this->securityService->getCurrentUser()->getId(),
            Config::CONTEXT_STOP_ON_ERROR->value
        );

        return $jobRun->getId();
    }

    /**
     * @param string[] $folderPaths
     */
    private function resolveCommonBasePath(array $folderPaths): string
    {
        if (count($folderPaths) === 1) {
            return dirname($folderPaths[0]);
        }

        $parts = array_map(
            static fn (string $path) => explode('/', trim($path, '/')),
            $folderPaths
        );
        $common = [];
        $minLength = min(array_map('count', $parts));

        for ($i = 0; $i < $minLength; $i++) {
            $segment = $parts[0][$i];
            foreach ($parts as $p) {
                if ($p[$i] !== $segment) {
                    break 2;
                }
            }
            $common[] = $segment;
        }

        return '/' . implode('/', $common);
    }

    /**
     * @param string[] $folderPaths
     */
    private function resolveDownloadFilename(array $folderPaths): string
    {
        if (count($folderPaths) !== 1) {
            return DownloadDefaults::DEFAULT_ZIP_FILENAME->value;
        }

        $folderName = basename($folderPaths[0]);
        if ($folderName === '') {
            $folderName = DownloadDefaults::DEFAULT_FOLDER_NAME->value;
        }

        return $folderName . DownloadDefaults::ZIP_EXTENSION->value;
    }
}
