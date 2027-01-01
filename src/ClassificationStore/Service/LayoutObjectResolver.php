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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementViewPermissionTrait;
use Pimcore\Model\DataObject\Concrete;

/**
 * @internal
 */
final readonly class LayoutObjectResolver implements LayoutObjectResolverInterface
{
    use ElementProviderTrait;
    use ElementViewPermissionTrait;

    public function __construct(
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        // Read by ElementViewPermissionTrait, which neither PHPStan nor Sonar follow for promoted properties
        /** @phpstan-ignore property.onlyWritten */
        private ServiceResolverInterface $serviceResolver, // NOSONAR: read by ElementViewPermissionTrait
        private SecurityServiceInterface $securityService,
    ) {
    }

    public function resolve(?int $objectId): ?Concrete
    {
        // `!== null`, not truthiness: only an omitted objectId is served without an object in
        // context. An objectId of 0 was supplied and does not resolve, so it is still a 404.
        if ($objectId === null) {
            return null;
        }

        $this->assertElementViewPermission(
            ElementTypes::TYPE_OBJECT,
            $objectId,
            $this->securityService->getCurrentUser()
        );

        $object = $this->concreteObjectResolver->getById($objectId);

        if (!$object) {
            throw new NotFoundException('Object', $objectId);
        }

        return $object;
    }
}
