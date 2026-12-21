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

namespace Pimcore\Bundle\StudioBackendBundle\Property\Repository;

use DateTimeInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Property\Predefined\PredefinedResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\Property\MappedParameter\PropertiesParameters;
use Pimcore\Bundle\StudioBackendBundle\Property\Schema\UpdatePredefinedProperty;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Property;
use Pimcore\Model\Property\Predefined;
use Pimcore\Model\Property\Predefined\Listing as PropertiesListing;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use function in_array;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class PropertyRepository implements PropertyRepositoryInterface
{
    use ElementProviderTrait;

    private const string DATE_TYPE = 'date';

    /**
     * The type column matches names regardless of case, accents and trailing spaces, so only the exact spelling
     * may pass; otherwise the type checked here could differ from the one read back.
     */
    private const string TYPE_PATTERN = '/^[a-z]*$/D';

    private const array ELEMENT_PROPERTY_TYPES = [
        ElementTypes::TYPE_DOCUMENT,
        ElementTypes::TYPE_ASSET,
        ElementTypes::TYPE_OBJECT,
    ];

    public function __construct(
        private FilterMapperServiceInterface $filterMapper,
        private PredefinedResolverInterface $predefinedResolver,
        private ListingFilterInterface $filterService,
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver
    ) {
    }

    /**
     * @throws NotWriteableException
     */
    public function createPredefinedProperty(): Predefined
    {
        if (!(new Predefined())->isWriteable()) {
            throw new NotWriteableException('Predefined Property');
        }

        $property = $this->predefinedResolver->create();
        $property->setCtype(ElementTypes::TYPE_DOCUMENT);
        $property->setName('New Property');
        $property->setKey('new_key');
        $property->setType('text');
        $property->save();

        return $property;
    }

    /**
     * @throws NotFoundException
     */
    public function getPredefinedProperty(string $id): Predefined
    {
        $predefined = $this->predefinedResolver->getById($id);
        if (!$predefined) {
            throw new NotFoundException('Property', $id);
        }

        return $predefined;
    }

    public function listProperties(PropertiesParameters $parameters): PropertiesListing
    {
        $listing = new PropertiesListing();
        $filterParameters = $this->filterMapper->map($parameters);

        return $this->filterService->applyFilters(
            $filterParameters,
            $listing
        );
    }

    /**
     * @throws ForbiddenException|InvalidArgumentException|NotFoundException|UserNotFoundException
     */
    public function updateElementProperties(ElementInterface $element, array $data): void
    {
        $this->checkPropertyTargetPermissions($element, $data['properties']);

        $properties = [];
        foreach ($data['properties'] as $propertyData) {
            $property = new Property();
            $property->setType($this->validateType($propertyData['type']));
            $property->setName($propertyData['key']);
            if ($property->getType() === self::DATE_TYPE) {
                $this->setDateData($property, $propertyData['data'] ?? null);
            } else {
                $property->setData($propertyData['data']);
            }
            $property->setInheritable($propertyData['inheritable']);
            $properties[$propertyData['key']] = $property;
        }
        $element->setProperties($properties);
    }

    /**
     * Requires the view permission on every referenced document/asset/object, unless the element
     * already references that target (unchanged reference).
     *
     * @throws ForbiddenException|NotFoundException|UserNotFoundException
     */
    private function checkPropertyTargetPermissions(ElementInterface $element, array $propertiesData): void
    {
        $currentTargets = null;
        $user = null;
        foreach ($propertiesData as $propertyData) {
            $type = $propertyData['type'] ?? null;
            $targetId = $propertyData['data'] ?? null;
            if (!in_array($type, self::ELEMENT_PROPERTY_TYPES, true) || !is_numeric($targetId)) {
                continue;
            }

            $currentTargets ??= $this->getCurrentPropertyTargets($element);
            $targetKey = ($propertyData['key'] ?? '') . '_' . $type . '_' . (int)$targetId;
            if (in_array($targetKey, $currentTargets, true)) {
                continue;
            }

            $user ??= $this->securityService->getCurrentUser();
            $this->assertTargetViewPermission($type, (int)$targetId, $user);
        }
    }

    /**
     * The same check as ElementViewPermissionTrait of the element endpoints: Element::isAllowed() (module
     * permission, workspaces and workflow places), and a target the user may not even list is reported as
     * not found.
     *
     * @throws ForbiddenException|NotFoundException
     */
    private function assertTargetViewPermission(string $type, int $targetId, UserInterface $user): void
    {
        $target = $this->getElement($this->serviceResolver, $type, $targetId);
        /** @var User $user */
        if ($target->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)) {
            return;
        }

        if (!$target->isAllowed(ElementPermissions::LIST_PERMISSION, $user)) {
            throw new NotFoundException($type, $targetId);
        }

        throw new ForbiddenException(sprintf('You dont have %s permission', ElementPermissions::VIEW_PERMISSION));
    }

    /**
     * @return array<int, string>
     */
    private function getCurrentPropertyTargets(ElementInterface $element): array
    {
        $targets = [];
        foreach ($element->getProperties() as $property) {
            $type = $property->getType();
            if (!in_array($type, self::ELEMENT_PROPERTY_TYPES, true)) {
                continue;
            }

            // read the raw value, Property::getData() would load the element
            $data = $property->getObjectVars()['data'] ?? null;
            if ($data instanceof ElementInterface) {
                $data = $data->getId();
            }

            if (is_numeric($data)) {
                $targets[] = $property->getName() . '_' . $type . '_' . (int)$data;
            }
        }

        return $targets;
    }

    /**
     * @throws NotFoundException
     */
    public function updatePredefinedProperty(string $id, UpdatePredefinedProperty $property): Predefined
    {
        $predefined = $this->getPredefinedProperty($id);

        $predefined->setName($property->getName());
        $predefined->setDescription($property->getDescription());
        $predefined->setKey($property->getKey());
        $predefined->setType($property->getType());
        $predefined->setData($property->getData());
        $predefined->setConfig($property->getConfig());
        $predefined->setCtype($property->getCtype());
        $predefined->setInheritable($property->isInheritable());

        $predefined->save();

        return $predefined;
    }

    /**
     * @throws NotFoundException
     */
    public function deletePredefinedProperty(string $id): void
    {
        $predefined = $this->getPredefinedProperty($id);

        $predefined->delete();
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateType(string $type): string
    {
        if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
            throw new InvalidArgumentException('Invalid property type');
        }

        return $type;
    }

    /**
     * Date data arrives as text or timestamp, but has to be stored as a date object to be readable again.
     *
     * @throws InvalidArgumentException
     */
    private function setDateData(Property $property, mixed $data): void
    {
        // Studio sends the timestamp 0 for a cleared date field
        if (in_array($data, [null, '', 0, '0', 0.0], true)) {
            $property->setData(null);

            return;
        }

        if ($data instanceof DateTimeInterface) {
            $property->setData($data);

            return;
        }

        if (is_string($data) || is_int($data) || is_float($data)) {
            $property->setDataFromEditmode($data);
        }

        if (!$property->getData() instanceof DateTimeInterface) {
            throw new InvalidArgumentException(
                sprintf('Invalid date value for property [%s]', $property->getName())
            );
        }
    }
}
