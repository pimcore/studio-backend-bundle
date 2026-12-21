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
use Pimcore\Bundle\StudioBackendBundle\Element\ExecutionEngine\AutomationAction\Messenger\Messages\RecycleBinMessage;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDeleteServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\AutomationAction\AbstractHandler;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Model\AbortActionData;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\StepConfig;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Trait\HandlerProgressTrait;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\PublishServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UserTopicServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use function ucfirst;

/**
 * @internal
 */
#[AsMessageHandler]
final class RecycleBinHandler extends AbstractHandler
{
    use HandlerProgressTrait;

    public function __construct(
        private readonly ElementDeleteServiceInterface $elementDeleteService,
        private readonly ElementServiceInterface $elementService,
        private readonly PublishServiceInterface $publishService,
        private readonly UserResolverInterface $userResolver,
        private readonly UserTopicServiceInterface $userTopicService,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    public function __invoke(RecycleBinMessage $message): void
    {
        $jobRun = $this->getJobRun($message);
        if (!$this->shouldBeExecuted($jobRun)) {
            return;
        }

        $validatedParameters = $this->validateFullParameters(
            $message,
            $jobRun,
            $this->userResolver
        );

        if ($validatedParameters instanceof AbortActionData) {
            $this->abort($validatedParameters);
        }

        $user = $validatedParameters->getUser();
        $subject = $validatedParameters->getSubject();
        $element = $this->getElementById(
            new ElementDescriptor($subject->getType(), $subject->getId()),
            $user,
            $this->elementService
        );

        // A snapshot must only be written for an element the user may actually delete, children included:
        // the later delete step refuses a child without delete permission or a locked one.
        $this->abortIfNotDeletable($element, $subject->getType(), $user);
        $childIds = $this->extractConfigFieldFromJobStepConfig($message, StepConfig::ITEMS_TO_DELETE->value);
        foreach ($childIds as $childId) {
            // Loaded like the delete step does, so a child the user may not view aborts here as well.
            $child = $this->getElementById(
                new ElementDescriptor($subject->getType(), $childId),
                $user,
                $this->elementService
            );
            $this->abortIfNotDeletable($child, $subject->getType(), $user);
        }

        $this->elementDeleteService->addElementToRecycleBin($element, $user);

        $this->updateProgress(
            $this->publishService,
            $this->userTopicService,
            $jobRun,
            $this->getJobStep($message)->getName()
        );
    }

    protected function configureStep(): void
    {
        // Required: a job without the list (created before it was passed) fails instead of skipping the children.
        $this->stepConfiguration->setRequired(StepConfig::ITEMS_TO_DELETE->value);
        $this->stepConfiguration->setAllowedTypes(
            StepConfig::ITEMS_TO_DELETE->value,
            StepConfig::CONFIG_TYPE_ARRAY->value
        );
    }

    /**
     * @throws Exception
     */
    private function abortIfNotDeletable(ElementInterface $element, string $elementType, UserInterface $user): void
    {
        /** @var User $user because of the core method */
        if (!$element->isAllowed(ElementPermissions::DELETE_PERMISSION, $user)) {
            $this->abort($this->getAbortData(
                Config::ELEMENT_PERMISSION_MISSING_MESSAGE->value,
                [
                    'userId' => $user->getId(),
                    'permission' => ElementPermissions::DELETE_PERMISSION,
                    'type' => ucfirst($elementType),
                    'id' => $element->getId(),
                ],
            ));
        }

        if ($element->isLocked()) {
            $this->abort($this->getAbortData(
                Config::ELEMENT_LOCKED_MESSAGE->value,
                [
                    'type' => ucfirst($elementType),
                    'id' => $element->getId(),
                ],
            ));
        }
    }
}
