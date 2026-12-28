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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Service;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ColumnReferenceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\ClassIdParametersInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreFilterValue;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ClassificationStoreConfig;
use function array_column;
use function implode;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class ClassificationStoreFilterValueResolver implements ClassificationStoreFilterValueResolverInterface
{
    public function __construct(
        private ColumnReferenceServiceInterface $columnReferenceService
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(
        array $rawFilterValue,
        mixed $parameters = null,
        string $fieldName = ''
    ): ClassificationStoreFilterValue {
        $classId = $parameters instanceof ClassIdParametersInterface ? $parameters->getClassId() : null;
        if ($classId !== null) {
            $reference = $this->resolveReference($classId, $fieldName, $rawFilterValue);

            if ($reference !== null) {
                $rawFilterValue['groupId'] = $reference->getGroupId();
                $rawFilterValue['keyId'] = $reference->getKeyId();
            }
        }

        if (!isset($rawFilterValue['groupId'])) {
            throw new InvalidArgumentException('Classificationstore filter need a groupId');
        }

        if (!isset($rawFilterValue['keyId'])) {
            throw new InvalidArgumentException('Classificationstore filter need a keyId');
        }

        if (!isset($rawFilterValue['value'])) {
            throw new InvalidArgumentException('Classificationstore filter need a value');
        }

        $variant = $rawFilterValue['variant'] ?? null;
        if ($variant !== null && (!is_string($variant) || $variant === '')) {
            throw new InvalidArgumentException('Classificationstore filter variant must be a non-empty string');
        }

        return new ClassificationStoreFilterValue(
            $rawFilterValue['groupId'],
            $rawFilterValue['keyId'],
            $rawFilterValue['value'],
            $variant,
            $this->resolveGroupScope($rawFilterValue['groupScope'] ?? null)
        );
    }

    /**
     * Absent means the one group the column is anchored to. Anything the enum does not name is
     * the caller's mistake, and `tryFrom` is what keeps it a 4xx rather than the 500 a \ValueError
     * from `from()` would become.
     *
     * @throws InvalidArgumentException
     */
    private function resolveGroupScope(mixed $rawGroupScope): ?ClassificationStoreGroupScope
    {
        if ($rawGroupScope === null) {
            return null;
        }

        $groupScope = is_string($rawGroupScope) ? ClassificationStoreGroupScope::tryFrom($rawGroupScope) : null;
        if ($groupScope === null) {
            throw new InvalidArgumentException(sprintf(
                'Classificationstore filter groupScope must be one of: %s',
                implode(', ', array_column(ClassificationStoreGroupScope::cases(), 'value'))
            ));
        }

        return $groupScope;
    }

    /**
     * @throws NotFoundException when the identifiers do not resolve in this installation
     */
    private function resolveReference(
        string $classId,
        string $fieldName,
        array $rawFilterValue
    ): ?ClassificationStoreConfig {
        try {
            return $this->columnReferenceService->resolve($classId, $fieldName, $rawFilterValue);
        } catch (InvalidArgumentException $exception) {
            throw new NotFoundException(
                'Classificationstore reference',
                $rawFilterValue['groupIdentifier'] . '/' . $rawFilterValue['keyIdentifier'],
                'identifiers',
                $exception
            );
        }
    }
}
