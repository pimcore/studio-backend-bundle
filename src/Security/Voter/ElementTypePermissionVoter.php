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

namespace Pimcore\Bundle\StudioBackendBundle\Security\Voter;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AccessDeniedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\RequestTrait;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use function array_key_exists;

/**
 * @internal
 */
final class ElementTypePermissionVoter extends Voter
{
    use RequestTrait;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly SecurityServiceInterface $securityService

    ) {
    }

    /**
     * {@inheritdoc}
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === UserPermissions::ELEMENT_TYPE_PERMISSION->value;
    }

    /**
     * @throws AccessDeniedException
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $elementType = $this->getElementTypeFromRequest();

        if (!$elementType || !array_key_exists($elementType, ElementTypes::TYPE_TO_USER_PERMISSION)) {
            return false;
        }

        return $this->securityService->getCurrentUser()->isAllowed(ElementTypes::TYPE_TO_USER_PERMISSION[$elementType]);
    }

    private function getElementTypeFromRequest(): string
    {
        $request = $this->getCurrentRequest($this->requestStack);

        return $request->attributes->getString('elementType');
    }
}
