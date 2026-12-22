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

namespace Pimcore\Bundle\StudioBackendBundle\Workflow\Service;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidActionTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\WorkflowActionSubmissionException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\SimpleUser;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\WorkflowActionTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Response\ActionSubmissionResponse;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Schema\SubmitAction;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Workflow\EventSubscriber\ChangePublishedStateSubscriber;
use Pimcore\Workflow\GlobalAction;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Notes\CustomHtmlServiceInterface;
use Pimcore\Workflow\Transition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\Transition as SymfonyTransition;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use function sprintf;

/**
 * @internal
 */
final class WorkflowActionService implements WorkflowActionServiceInterface
{
    use DatabaseErrorTrait;
    use ElementProviderTrait;

    private array $usersCache = [];

    public function __construct(
        private readonly Manager $workflowManager,
        private readonly Registry $workflowRegistry,
        private readonly SecurityServiceInterface $securityService,
        private readonly ServiceProviderInterface $actionSubmitterLocator,
        private readonly ServiceResolverInterface $serviceResolver,
        private readonly UserServiceInterface $userService,
        // lazy: the data service depends on the workflow details service, whose hydrators depend on this service
        #[Autowire(lazy: true)]
        private readonly DataServiceInterface $objectDataService,
    ) {
    }

    public function submitAction(
        UserInterface $user,
        SubmitAction $parameters
    ): ActionSubmissionResponse {
        $element = $this->getElement(
            $this->serviceResolver,
            $parameters->getElementType(),
            $parameters->getElementId(),
        );

        $this->securityService->hasElementModulePermission($element, $user);
        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::VIEW_PERMISSION
        );

        try {
            $workflow = $this->workflowRegistry->get(
                $element,
                $parameters->getWorkflowName()
            );
        } catch (Exception $exception) {
            throw new WorkflowActionSubmissionException(
                $parameters->getTransition(),
                $exception->getMessage(),
                previous: $this->databaseCause($exception)
            );
        }

        $actionType = $parameters->getActionType();
        if (!$this->actionSubmitterLocator->has($actionType)) {
            throw new InvalidActionTypeException($actionType);
        }

        $this->checkActionPermissions($element, $user, $actionType, $parameters);

        $subject = $this->getLatestDraftElement($element, $user);
        // The action saves the subject (a new version for a draft): attribute that save to the submitting
        // user, like the classic admin UI and WorkflowDetailsService do. Covers the draft and the no-draft case.
        $subject->setUserModification($user->getId());

        return $this->actionSubmitterLocator->get($actionType)->submit(
            $subject,
            $workflow,
            $parameters
        );
    }

    /**
     * Workflow actions are applied to the user's latest draft of the element (like in the classic admin
     * UI and like the allowed transitions are computed in WorkflowDetailsService), so that a transition
     * saves or publishes the draft's data instead of the published state, and is checked against the
     * place the draft is in. Elements without a draft are used as they are.
     */
    private function getLatestDraftElement(ElementInterface $element, UserInterface $user): ElementInterface
    {
        $version = $this->getLatestVersionForUser($element, $user);
        $draftElement = $this->getVersionData($element, $version);

        if ($draftElement === $element) {
            return $element;
        }

        if ($draftElement instanceof Concrete && $element instanceof Concrete) {
            $this->objectDataService->handleDraftData($draftElement, $element);
        }

        return $draftElement;
    }

    public function enrichActionNotes(
        GlobalAction|Transition $action,
        Concrete|Folder $object,
        array $notes
    ): array {
        if (empty($notes)) {
            return $notes;
        }

        $notes['commentPrefill'] = '';
        if (!empty($notes['commentGetterFn'])) {
            $commentGetterFn = $notes['commentGetterFn'];
            $notes['commentPrefill'] = $object->$commentGetterFn();
        }

        if (isset($notes['customHtml'])) {
            $notes['customHtml'] = $this->enrichCustomHtmlField(
                $object,
                $notes['customHtml'],
                $action->getCustomHtmlService()
            );
        }

        if (isset($notes['additionalFields'])) {
            $notes['additionalFields'] = $this->enrichNoteAdditionalFields($notes['additionalFields']);
        }

        return $notes;
    }

    /**
     * @return GlobalAction[]
     */
    public function getGlobalActions(
        WorkflowInterface $workflow,
        ElementInterface $element
    ): array {
        $globalActions = [];
        $allGlobalActions = $this->workflowManager->getGlobalActions($workflow->getName());
        $user = $this->securityService->getCurrentUser();
        foreach ($allGlobalActions as $globalAction) {
            if (!$globalAction->isGuardValid($workflow, $element)) {
                continue;
            }

            if (!$this->hasAnyPermission(
                $element,
                $user,
                $this->getGlobalActionPermissions($element, $globalAction)
            )) {
                continue;
            }

            $globalActions[] = $globalAction;
        }

        return $globalActions;
    }

    /**
     * @return SymfonyTransition[]
     */
    public function getSubmittableTransitions(
        WorkflowInterface $workflow,
        ElementInterface $element
    ): array {
        $user = $this->securityService->getCurrentUser();
        $transitions = [];
        foreach ($workflow->getEnabledTransitions($element) as $transition) {
            $permissions = $this->getTransitionPermissions(
                $element,
                $transition instanceof Transition ? $transition : null
            );
            if ($this->hasAnyPermission($element, $user, $permissions)) {
                $transitions[] = $transition;
            }
        }

        return $transitions;
    }

    /**
     * @throws ForbiddenException
     */
    private function checkActionPermissions(
        ElementInterface $element,
        UserInterface $user,
        string $actionType,
        SubmitAction $parameters
    ): void {
        $workflowName = $parameters->getWorkflowName();
        $actionName = $parameters->getTransition();

        $permissions = match ($actionType) {
            WorkflowActionTypes::TRANSITION_ACTION => $this->getTransitionPermissions(
                $element,
                $this->getPimcoreTransition($workflowName, $actionName)
            ),
            WorkflowActionTypes::GLOBAL_ACTION => $this->getGlobalActionPermissions(
                $element,
                $this->workflowManager->getGlobalAction($workflowName, $actionName)
            ),
            default => $this->getSavePermissions($element),
        };

        if (!$this->hasAnyPermission($element, $user, $permissions)) {
            throw new ForbiddenException(
                sprintf('Missing permission to submit the workflow action "%s" on this element', $actionName)
            );
        }
    }

    private function getPimcoreTransition(string $workflowName, string $transitionName): ?Transition
    {
        try {
            $transition = $this->workflowManager->getTransitionByName($workflowName, $transitionName);
        } catch (Exception) {
            return null;
        }

        return $transition instanceof Transition ? $transition : null;
    }

    /**
     * Permissions of which at least one is needed to apply the given transition.
     *
     * @return string[]
     */
    private function getTransitionPermissions(ElementInterface $element, ?Transition $transition): array
    {
        if ($element instanceof Asset) {
            return [ElementPermissions::PUBLISH_PERMISSION];
        }

        return match ($transition?->getChangePublishedState()) {
            ChangePublishedStateSubscriber::FORCE_PUBLISHED => [ElementPermissions::PUBLISH_PERMISSION],
            ChangePublishedStateSubscriber::FORCE_UNPUBLISHED => [ElementPermissions::UNPUBLISH_PERMISSION],
            ChangePublishedStateSubscriber::SAVE_VERSION => [
                ElementPermissions::SAVE_PERMISSION,
                ElementPermissions::PUBLISH_PERMISSION,
            ],
            default => $this->getSavePermissions($element),
        };
    }

    /**
     * Permissions of which at least one is needed to apply the given global action.
     * An empty list means that no permission beyond view is needed.
     *
     * @return string[]
     */
    private function getGlobalActionPermissions(ElementInterface $element, ?GlobalAction $globalAction): array
    {
        if ($globalAction !== null && $globalAction->getSaveSubject() === false) {
            return [];
        }

        return $this->getSavePermissions($element);
    }

    /**
     * Permissions of which at least one is needed to save the element in its persisted state.
     *
     * @return string[]
     */
    private function getSavePermissions(ElementInterface $element): array
    {
        if ($element instanceof Asset) {
            return [ElementPermissions::PUBLISH_PERMISSION];
        }

        if ($element instanceof Folder || $element instanceof DocumentFolder) {
            return [ElementPermissions::SAVE_PERMISSION];
        }

        if (($element instanceof Concrete || $element instanceof Document) && $element->isPublished()) {
            return [ElementPermissions::PUBLISH_PERMISSION];
        }

        return [ElementPermissions::SAVE_PERMISSION, ElementPermissions::PUBLISH_PERMISSION];
    }

    /**
     * @param string[] $permissions
     */
    private function hasAnyPermission(ElementInterface $element, UserInterface $user, array $permissions): bool
    {
        if ($permissions === []) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                $this->securityService->hasElementPermission($element, $user, $permission);

                return true;
            } catch (ForbiddenException) {
                continue;
            }
        }

        return false;
    }

    private function enrichCustomHtmlField(
        ElementInterface $element,
        array $customHtml,
        ?CustomHtmlServiceInterface $customHtmlService
    ): array {
        $customHtml['values'] = [];
        if ($customHtmlService === null) {
            return $customHtml;
        }

        foreach (['top', 'center', 'bottom'] as $position) {
            $customHtml['values'][$position] = $customHtmlService->renderHtmlForRequestedPosition($element, $position);
        }

        return $customHtml;
    }

    private function enrichNoteAdditionalFields(array $additionalFields): array
    {
        if (empty($additionalFields)) {
            return $additionalFields;
        }

        foreach ($additionalFields as $index => $additionalField) {

            if (isset($additionalField['fieldTypeSettings']['fieldtype']) &&
                $additionalField['fieldTypeSettings']['fieldtype'] === 'user'
            ) {
                $additionalFields[$index]['fieldTypeSettings']['options'] = $this->getUserOptions();
            }
        }

        return $additionalFields;
    }

    private function getUserOptions(): array
    {
        if (!empty($this->usersCache)) {
            return $this->usersCache;
        }

        /** @var SimpleUser $user */
        foreach ($this->userService->getUsers()->getItems() as $user) {
            $this->usersCache[] = [
                'key' => $user->getUsername(),
                'value' => $user->getId(),
            ];
        }

        return $this->usersCache;
    }
}
