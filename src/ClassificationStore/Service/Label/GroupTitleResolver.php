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

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\GroupConfigResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;

/**
 * @internal
 */
final readonly class GroupTitleResolver implements GroupTitleResolverInterface
{
    public function __construct(
        private GroupConfigResolverInterface $groupConfigResolver,
        private ResolvedLabelProviderInterface $labelResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(int $groupId, string $language): ResolvedLabel
    {
        $groupConfig = $this->groupConfigResolver->getById($groupId);

        if (!$groupConfig instanceof GroupConfig) {
            return ResolvedLabel::none();
        }

        $resolved = $this->labelResolver->resolveTitle($groupConfig, $language);
        if ($resolved->getValue() !== null) {
            return $resolved;
        }

        // the technical name is the group's own column, stored but in no particular language
        return ResolvedLabel::fromOwnColumn($groupConfig->getName());
    }

    /**
     * {@inheritdoc}
     */
    public function preload(array $groupIds, string $language): void
    {
        $this->labelResolver->preload(LabelEntityType::Group, $groupIds, $language);
    }
}
