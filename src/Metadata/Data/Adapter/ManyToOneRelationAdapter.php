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

namespace Pimcore\Bundle\StudioBackendBundle\Metadata\Data\Adapter;

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\DataDenormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\MetaDataAdapterInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\AdapterLoader;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
#[AutoconfigureTag(AdapterLoader::METADATA_ADAPTER_TAG->value)]
final readonly class ManyToOneRelationAdapter implements
    MetaDataAdapterInterface,
    DataNormalizerInterface,
    DataDenormalizerInterface
{
    use ElementProviderTrait;

    public function __construct(
        private ServiceResolverInterface $serviceResolver,
        private ElementDataServiceInterface $elementDataService,
    ) {
    }

    public function normalize(mixed $value, string $type): ?array
    {
        if (!$value instanceof ElementInterface) {
            return null;
        }

        // GHSA-pg5f-74vr-w237: a metadata relation can point at any element id, so path, subtype and
        // publish state of the target are only handed out to a user who is allowed to view it.
        $hasViewAccess = $this->elementDataService->getRelatedElementData($value)->getHasViewAccess();
        $isPublished = ($value instanceof Concrete || $value instanceof Document) ? $value->isPublished() : null;

        return [
            'id' => $value->getId(),
            'type' => $this->getElementType($value, true),
            'fullPath' => $hasViewAccess ? $value->getRealFullPath() : '',
            'subtype' => $hasViewAccess ? $value->getType() : '',
            'isPublished' => $hasViewAccess ? $isPublished : null,
            'hasViewAccess' => $hasViewAccess,
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    public function denormalize(
        array $customMetadata,
        UserInterface $user,
        array $existingMetadata = [],
        bool $isPatch = false
    ): ?ElementInterface {
        $value = $customMetadata['data'] ?? null;
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        // Returning null would clear the stored relation, so a value that cannot be stored is refused.
        // The message must not tell why a target cannot be used, e.g. whether it exists.
        return $this->findTarget($value, $customMetadata['type'], $user) ?? throw new InvalidArgumentException(sprintf(
            'The value %s of metadata "%s" cannot be stored',
            json_encode($value),
            $customMetadata['name'] ?? ''
        ));
    }

    private function findTarget(mixed $value, string $metadataType, UserInterface $user): ?ElementInterface
    {
        if (!is_array($value) || !is_string($value['type'] ?? null) || !$this->isId($value['id'] ?? null)) {
            return null;
        }

        try {
            $element = $this->getElement($this->serviceResolver, $metadataType, (int)$value['id']);
        } catch (NotFoundException) {
            return null;
        }

        return $this->isTypeOfTarget($value['type'], $metadataType, $element, $user) ? $element : null;
    }

    /**
     * The default value of a predefined metadata definition names the subtype of the target, not its type.
     */
    private function isTypeOfTarget(
        string $type,
        string $metadataType,
        ElementInterface $element,
        UserInterface $user
    ): bool {
        $coreType = $this->getCoreElementType($type);
        if ($coreType === $metadataType) {
            return true;
        }

        // The answer must not tell the subtype of a target to a user who may not view it.
        if ($user instanceof User && $element->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)) {
            return $type === $element->getType();
        }

        // Without view access only a type naming another kind of element is refused.
        // "document" is also a subtype of assets.
        $otherTypes = match ($metadataType) {
            ElementTypes::TYPE_ASSET => [ElementTypes::TYPE_OBJECT],
            ElementTypes::TYPE_DOCUMENT => [ElementTypes::TYPE_ASSET, ElementTypes::TYPE_OBJECT],
            default => [ElementTypes::TYPE_ASSET, ElementTypes::TYPE_DOCUMENT],
        };

        return !in_array($coreType, $otherTypes, true);
    }

    private function isId(mixed $id): bool
    {
        // PHP casts a string beyond the integer range to PHP_INT_MAX, which would name another element.
        return is_int($id) || (is_string($id) && ctype_digit($id) && (int)$id < PHP_INT_MAX);
    }
}
