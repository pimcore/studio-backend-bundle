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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMap;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapConfirm;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapForget;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInferenceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function ksort;
use function mb_strlen;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class LabelLocaleMapService implements LabelLocaleMapServiceInterface
{
    private const int CANONICAL_COLUMN_MAX_LENGTH = 190;

    private const int SOURCE_COLUMN_MAX_LENGTH = 255;

    private const int LANGUAGE_MAX_LENGTH = 16;

    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private LabelLocaleMapRepositoryInterface $labelLocaleMapRepository,
        private LabelColumnInferenceInterface $inference,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getMap(int $storeId): LabelLocaleMap
    {
        $this->resolveStore($storeId);

        return $this->currentMap($storeId);
    }

    /**
     * {@inheritdoc}
     */
    public function confirm(int $storeId, LabelLocaleMapConfirm $parameters): LabelLocaleMap
    {
        $this->resolveStore($storeId);

        $sourceColumn = $parameters->getSourceColumn();
        $language = $parameters->getLanguage();

        // the locale itself is not checked against the configured languages, the same rule the label
        // table keeps: a label is data, and one for a locale not enabled yet is kept and not reached
        $this->guardLength(strlen($language), self::LANGUAGE_MAX_LENGTH, 'Language');
        $this->guardLength(mb_strlen($sourceColumn), self::SOURCE_COLUMN_MAX_LENGTH, 'Source column');

        $this->labelLocaleMapRepository->confirm(
            $storeId,
            $sourceColumn,
            $this->canonicalize($sourceColumn),
            $language
        );

        return $this->currentMap($storeId);
    }

    /**
     * {@inheritdoc}
     */
    public function forget(int $storeId, LabelLocaleMapForget $parameters): void
    {
        $this->resolveStore($storeId);

        // a column nothing confirmed matches no row, which is already the answer the caller asked for
        $this->labelLocaleMapRepository->forget(
            $storeId,
            $this->canonicalize($parameters->getSourceColumn())
        );
    }

    /**
     * The map carries no foreign key to the store table, so an unknown store is confirmed here
     * rather than written as a row nothing will ever read.
     */
    private function resolveStore(int $storeId): void
    {
        $this->storeRepository->getById($storeId);
    }

    /**
     * The form the binder looks the column up under, derived through the inference the binder
     * itself uses, so that no client computes it and the two cannot disagree on the next import.
     *
     * @throws InvalidArgumentException
     */
    private function canonicalize(string $sourceColumn): string
    {
        $canonical = $this->inference->canonicalize($sourceColumn);

        if ($canonical === '') {
            throw new InvalidArgumentException(sprintf(
                'Source column "%s" canonicalises to nothing, so no import could look it up.',
                $sourceColumn
            ));
        }

        $this->guardLength(
            mb_strlen($canonical),
            self::CANONICAL_COLUMN_MAX_LENGTH,
            'Canonical form of the source column'
        );

        return $canonical;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function guardLength(int $length, int $maximum, string $subject): void
    {
        if ($length > $maximum) {
            throw new InvalidArgumentException(sprintf(
                '%s is longer than the %d the locale map stores.',
                $subject,
                $maximum
            ));
        }
    }

    private function currentMap(int $storeId): LabelLocaleMap
    {
        $map = $this->labelLocaleMapRepository->getMap($storeId);
        ksort($map);

        $entries = [];
        foreach ($map as $canonicalColumn => $language) {
            $entries[] = new LabelLocaleMapEntry($canonicalColumn, $language);
        }

        return new LabelLocaleMap($storeId, $entries);
    }
}
