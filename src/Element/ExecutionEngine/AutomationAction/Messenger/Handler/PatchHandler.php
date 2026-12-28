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

namespace Pimcore\Bundle\StudioBackendBundle\Element\ExecutionEngine\AutomationAction\Messenger\Handler;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\ExecutionEngine\AutomationAction\Messenger\Messages\PatchMessage;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ActingUserServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementContextServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\AutomationAction\AbstractHandler;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Model\AbortActionData;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Trait\HandlerProgressTrait;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\PublishServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UserTopicServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final class PatchHandler extends AbstractHandler
{
    use ElementProviderTrait;
    use HandlerProgressTrait;

    public function __construct(
        private readonly PatchServiceInterface $patchService,
        private readonly PublishServiceInterface $publishService,
        private readonly ElementServiceInterface $elementService,
        private readonly UserResolverInterface $userResolver,
        private readonly UserTopicServiceInterface $userTopicService,
        private readonly ElementContextServiceInterface $elementContextService,
        private readonly ActingUserServiceInterface $actingUserService,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    public function __invoke(PatchMessage $message): void
    {
        $jobRun = $this->getJobRun($message);
        if (!$this->shouldBeExecuted($jobRun)) {
            return;
        }

        $validatedParameters = $this->validateFullParameters(
            $message,
            $jobRun,
            $this->userResolver,
        );

        if ($validatedParameters instanceof AbortActionData) {
            $this->abort($validatedParameters);
        }

        $element = $this->getElementById(
            $validatedParameters->getSubject(),
            $validatedParameters->getUser(),
            $this->elementService
        );
        $elementId = $element->getId();
        $elementType = $this->getElementType($element, true);
        $folderId = $this->extractConfigFieldFromJobStepConfig($message, StepConfig::FOLDER_TO_EXPORT->value);
        $jobEnvironmentData = $jobRun->getJob()?->getEnvironmentData();

        $patchDataKey = $folderId ?? $elementId;
        if (!isset($jobEnvironmentData[$patchDataKey])) {
            $this->abort($this->getAbortData(
                Config::ELEMENT_PATCH_FAILED_MESSAGE->value,
                [
                    'type' => $elementType,
                    'id' => $element->getId(),
                    'message' => Config::NO_ELEMENT_DATA_FOUND->value,
                ],
            ));
        }

        try {
            // The worker boots with the CLI element context, which hides unpublished elements: the
            // relation getters would drop them and "Add"/"Remove" would save the shortened list.
            $this->elementContextService->runInStudioContext(
                fn () => $this->actingUserService->runAsUser(
                    $validatedParameters->getUser(),
                    fn () => $this->patchService->patchElement(
                        $element,
                        $elementType,
                        $jobEnvironmentData[$patchDataKey],
                        $validatedParameters->getUser()
                    )
                )
            );
        } catch (Exception $exception) {
            $this->abort($this->getAbortData(
                Config::ELEMENT_PATCH_FAILED_MESSAGE->value,
                [
                    'type' => $elementType,
                    'id' => $elementId,
                    'message' => $exception->getMessage(),
                ],
            ));
        }

        $this->updateProgress(
            $this->publishService,
            $this->userTopicService,
            $jobRun,
            $this->getJobStep($message)->getName(),
            1,
            $jobRun->getTotalElements()
        );
    }

    protected function configureStep(): void
    {
        $this->stepConfiguration->setDefault(StepConfig::FOLDER_TO_EXPORT->value, null);
        $this->stepConfiguration->setAllowedTypes(
            StepConfig::FOLDER_TO_EXPORT->value,
            [StepConfig::CONFIG_TYPE_INT->value, 'null']
        );
    }
}
