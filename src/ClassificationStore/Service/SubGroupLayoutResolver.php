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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\SubGroupLayout;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_filter;
use function array_map;
use function array_values;

/**
 * @internal
 */
final readonly class SubGroupLayoutResolver implements SubGroupLayoutResolverInterface
{
    public function __construct(
        private SubGroupRepositoryInterface $subGroupConfigurationRepository,
        private ResolvedLabelProviderInterface $labelResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(array $keys, int $storeId): array
    {
        $identifiers = [];
        foreach ($keys as $key) {
            $identifier = $key->getSubGroup();
            if ($identifier === null) {
                continue;
            }

            // valued as well as keyed: array_keys() would hand back an all digit identifier as an int
            $identifiers[$identifier] = $identifier;
        }

        if (empty($identifiers)) {
            return [];
        }

        $configs = $this->subGroupConfigurationRepository->getByIdentifiers(
            $storeId,
            array_values($identifiers)
        );

        $language = $this->labelLanguageResolver->getLabelLanguage();
        // one statement for the whole vocabulary of the group, instead of a label query per entry
        $this->labelResolver->preload(
            LabelEntityType::SubGroup,
            array_filter(array_map(static fn (SubGroupConfig $config): ?int => $config->getId(), $configs)),
            $language
        );

        $subGroups = [];
        foreach ($identifiers as $identifier) {
            $config = $configs[$identifier] ?? null;
            if (!$config) {
                continue;
            }

            $resolved = $this->labelResolver->resolveTitle($config, $language);

            $subGroups[] = new SubGroupLayout(
                identifier: $identifier,
                name: $config->getName(),
                description: $config->getDescription(),
                // the entry's own label row, falling back to its name, which is what it rendered before
                title: $resolved->getValue() ?? $config->getName(),
                // only a label row is a translation; a name is the same string in every language
                titleTranslated: $resolved->isFromLabelRow(),
            );
        }

        return $subGroups;
    }
}
