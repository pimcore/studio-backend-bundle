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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\GroupLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;

/**
 * @internal
 */
final readonly class GroupLayoutHydrator implements GroupLayoutHydratorInterface
{
    public function __construct(
        private ResolvedLabelProviderInterface $labelResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
    ) {
    }

    public function hydrate(array $keys, GroupConfig $group, array $subGroups = []): GroupLayout
    {
        $resolved = $this->labelResolver->resolveTitle($group, $this->labelLanguageResolver->getLabelLanguage());

        return new GroupLayout(
            id: $group->getId(),
            name: $group->getName(),
            description: $group->getDescription(),
            keys: $keys,
            // the group's own label row, falling back to its name, which is what it rendered before
            title: $resolved->getValue() ?? $group->getName(),
            subGroups: $subGroups,
            // only a label row is a translation; a name is the same string in every language
            titleTranslated: $resolved->isFromLabelRow(),
        );
    }
}
