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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepositoryInterface;

/**
 * The store's confirmed map is the only thing that binds a column; inference only proposes.
 *
 * @internal
 */
final readonly class LabelColumnBinder implements LabelColumnBinderInterface
{
    public function __construct(
        private LabelColumnInferenceInterface $inference,
        private LabelLocaleMapRepositoryInterface $labelLocaleMapRepository,
        private ToolResolverInterface $toolResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function bind(?int $storeId, array $sourceColumns): LabelColumnBindings
    {
        $map = $storeId === null ? [] : $this->labelLocaleMapRepository->getMap($storeId);
        $languages = $this->toolResolver->getValidLanguages();
        $bindings = [];

        foreach ($sourceColumns as $sourceColumn) {
            $canonical = $this->inference->canonicalize($sourceColumn);

            // a column of nothing but whitespace canonicalises away; it is decided like any other,
            // which answers unmapped, rather than dropped out of the report without a word
            if (isset($bindings[$canonical])) {
                continue;
            }

            $bindings[$canonical] = $this->decide($sourceColumn, $map[$canonical] ?? null, $languages);
        }

        return new LabelColumnBindings($this->inference, $bindings);
    }

    /**
     * A confirmed language is taken as it stands, an unconfigured one included: a label is data.
     *
     * @param string[] $languages
     */
    private function decide(string $sourceColumn, ?string $confirmed, array $languages): LabelColumnBinding
    {
        if ($confirmed !== null) {
            return LabelColumnBinding::bound($sourceColumn, $confirmed);
        }

        $candidates = $this->inference->propose($sourceColumn, $languages);

        return $candidates === []
            ? LabelColumnBinding::unmapped($sourceColumn)
            : LabelColumnBinding::ambiguous($sourceColumn, $candidates);
    }
}
