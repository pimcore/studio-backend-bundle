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
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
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
        return $this->findTarget($value, $customMetadata['type']) ?? throw new InvalidArgumentException(sprintf(
            'The value %s of metadata "%s" cannot be stored',
            json_encode($value),
            $customMetadata['name'] ?? ''
        ));
    }

    private function findTarget(mixed $value, string $metadataType): ?ElementInterface
    {
        if (!is_array($value) || !is_string($value['type'] ?? null) || !$this->isId($value['id'] ?? null)) {
            return null;
        }

        try {
            $element = $this->getElement($this->serviceResolver, $metadataType, (int)$value['id']);
        } catch (NotFoundException) {
            return null;
        }

        // The default value of a predefined metadata definition names the subtype of the target, not its type.
        $isOfType = $this->getCoreElementType($value['type']) === $metadataType
            || $value['type'] === $element->getType();

        return $isOfType ? $element : null;
    }

    private function isId(mixed $id): bool
    {
        return is_int($id) || (is_string($id) && ctype_digit($id));
    }
}
