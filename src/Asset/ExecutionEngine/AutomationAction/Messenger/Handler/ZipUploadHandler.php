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

namespace Pimcore\Bundle\StudioBackendBundle\Asset\ExecutionEngine\AutomationAction\Messenger\Handler;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\ExecutionEngine\AutomationAction\Messenger\Messages\ZipUploadMessage;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine\ZipArchiveExtractorInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine\ZipServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\AutomationAction\AbstractHandler;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Model\AbortActionData;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\EnvironmentVariables;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\JobRunContext;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Trait\HandlerProgressTrait;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\PublishServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UserTopicServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use ZipArchive;
use function count;

/**
 * @internal
 */
#[AsMessageHandler]
final class ZipUploadHandler extends AbstractHandler
{
    use HandlerProgressTrait;

    private const LOCAL_ZIP_FOLDER_NAME = 'studio-backend-local';

    public function __construct(
        private readonly Filesystem $fileSystem,
        private readonly PublishServiceInterface $publishService,
        private readonly StorageServiceInterface $storageService,
        private readonly UserResolverInterface $userResolver,
        private readonly UserTopicServiceInterface $userTopicService,
        private readonly UploadServiceInterface $uploadService,
        private readonly ZipServiceInterface $zipService,
        private readonly ZipArchiveExtractorInterface $archiveExtractor,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    public function __invoke(ZipUploadMessage $message): void
    {
        $jobRun = $this->getJobRun($message);
        if (!$this->shouldBeExecuted($jobRun)) {
            return;
        }
        $validatedParameters = $this->validateFullParameters(
            $message,
            $jobRun,
            $this->userResolver,
            [
                EnvironmentVariables::PARENT_ID->value,
            ],
        );

        if ($validatedParameters instanceof AbortActionData) {
            $this->abort($validatedParameters);
        }

        $archiveId = $validatedParameters->getSubject()->getType();
        $extractTargetPath = $this->zipService->getTempFilePath(
            $archiveId,
            ZipServiceInterface::UPLOAD_ZIP_FOLDER_NAME
        );
        $localExtractTargetPath = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/' .
            $extractTargetPath . '/' .
            self::LOCAL_ZIP_FOLDER_NAME;
        $archive = null;

        try {
            $this->fileSystem->mkdir($localExtractTargetPath);

            $archive = $this->zipService->downloadZipFileFromFlysystem(
                $archiveId,
                ZipServiceInterface::UPLOAD_ZIP_FOLDER_NAME,
                ZipServiceInterface::UPLOAD_ZIP_FILE_NAME,
                $localExtractTargetPath
            );

            $elements = $this->archiveExtractor->extract(
                $archive,
                $localExtractTargetPath
            );

            if (empty($elements)) {
                $this->abort($this->getAbortData(
                    Config::FILE_NOT_FOUND_FOR_JOB_RUN->value,
                    [
                        'type' => ElementTypes::TYPE_ARCHIVE,
                        'id' => $archiveId,
                    ],
                ));
            }

            $stepElementsForProgress = count($elements) + 1;
            $files = [];
            foreach ($elements as $element) {
                if (!$this->shouldBeExecuted($jobRun)) {
                    return;
                }
                $this->storageService->copyElementToFlysystem(
                    $element['path'],
                    $element['sourcePath'],
                    $extractTargetPath
                );

                if ($element['type'] === ElementTypes::TYPE_ASSET) {
                    $element['sourcePath'] = $extractTargetPath . '/' . $element['path'];
                    $files[] = $element;
                }

                $this->updateProgress(
                    $this->publishService,
                    $this->userTopicService,
                    $jobRun,
                    $this->getJobStep($message)->getName(),
                    $stepElementsForProgress
                );
            }
            $childJobRunId = $this->uploadService->uploadAssetsAsynchronously(
                $validatedParameters->getUser(),
                $files,
                $validatedParameters->getEnvironmentData()[EnvironmentVariables::PARENT_ID->value],
                $this->zipService->getTempFilePath(
                    $archiveId,
                    ZipServiceInterface::UPLOAD_ZIP_FOLDER_NAME
                )
            );

            $this->updateJobRunContext($jobRun, JobRunContext::CHILD_JOB_RUN->value, $childJobRunId);

            $this->updateProgress(
                $this->publishService,
                $this->userTopicService,
                $jobRun,
                $this->getJobStep($message)->getName(),
                $stepElementsForProgress
            );

        } catch (Exception $exception) {
            $this->abort($this->getAbortData(
                Config::ZIP_FILE_UPLOAD_FAILED_MESSAGE->value,
                ['message' => $exception->getMessage()],
            ));
        } finally {
            if ($archive instanceof ZipArchive) {
                // close the archive before removing the local folder, an open handle
                // prevents removing the folder on network based file systems
                @$archive->close();
            }
            $this->storageService->cleanUpLocalFolder($localExtractTargetPath);
        }
    }
}
