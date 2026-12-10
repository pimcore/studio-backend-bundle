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

namespace Pimcore\Bundle\StudioBackendBundle\Metadata\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\UserInterface;
use Pimcore\Normalizer\NormalizerInterface;
use TypeError;
use function is_scalar;
use function method_exists;
use function sprintf;

/**
 * @internal
 */
final readonly class DataResolverServiceService implements DataResolverServiceInterface
{
    public function __construct(private DataAdapterServiceInterface $dataAdapterService)
    {
    }

    public function prepareData(array $customMetadata): array
    {
        foreach ($customMetadata as $key => $metadata) {
            $customMetadata[$key]['data'] = $metadata['data'] ?? '';
        }

        return $customMetadata;
    }

    /**
     * {@inheritdoc}
     */
    public function normalizeData(array $customMetadata): mixed
    {
        $adapter = $this->dataAdapterService->getNormalizerAdapter($customMetadata['type']);
        if ($adapter === null) {
            return $customMetadata['data'];
        }

        if ($adapter instanceof NormalizerInterface) {
            return $adapter->normalize($customMetadata['data']);
        }

        return $adapter->normalize($customMetadata['data'], $customMetadata['type']);
    }

    /**
     * {@inheritdoc}
     */
    public function denormalizeData(
        array $customMetadata,
        UserInterface $user,
        string $adapterType,
        array $existingMetadata = [],
        bool $isPatch = false
    ): mixed {
        $adapter = $this->dataAdapterService->getDenormalizerAdapter($adapterType);
        // A patch entry need not carry the type; adapters check the value against the type of the metadata.
        $customMetadata['type'] = $adapterType;
        if ($adapter !== null && !$adapter instanceof NormalizerInterface) {
            return $adapter->denormalize($customMetadata, $user, $existingMetadata, $isPatch);
        }

        return $this->denormalizeByDataDefinition($adapter, $customMetadata);
    }

    /**
     * For types without a Studio adapter. The core stores scalar values only and drops anything else without an
     * error, so a list or object which the data definition of the type does not turn into a scalar is refused.
     *
     * @throws InvalidArgumentException
     */
    private function denormalizeByDataDefinition(?NormalizerInterface $definition, array $customMetadata): mixed
    {
        $data = $customMetadata['data'];
        // Empty values clear; a data definition need not accept them.
        if ($data === null || $data === '' || $data === []) {
            return $data === '' ? '' : null;
        }

        if (is_scalar($data)) {
            return $definition === null ? $data : $definition->denormalize($data);
        }

        try {
            $value = $definition === null ? $data : $definition->denormalize($data);
            $stored = $this->convertForStorage($definition, $value, $customMetadata);
        } catch (TypeError $exception) {
            // e.g. the user data definition declares an int as result
            throw $this->createRefusal($customMetadata, $exception);
        }

        if (!is_scalar($stored)) {
            throw $this->createRefusal($customMetadata);
        }

        return $value;
    }

    /**
     * The conversions the core applies to a value before it writes it.
     */
    private function convertForStorage(?NormalizerInterface $definition, mixed $value, array $customMetadata): mixed
    {
        if ($definition === null) {
            return $value;
        }

        if (method_exists($definition, 'transformSetterData')) {
            $value = $definition->transformSetterData($value, $customMetadata);
        }

        return method_exists($definition, 'getDataForResource')
            ? $definition->getDataForResource($value, $customMetadata)
            : $value;
    }

    private function createRefusal(array $customMetadata, ?TypeError $previous = null): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'The value %s of metadata "%s" cannot be stored',
            json_encode($customMetadata['data']),
            $customMetadata['name'] ?? ''
        ), $previous);
    }
}
