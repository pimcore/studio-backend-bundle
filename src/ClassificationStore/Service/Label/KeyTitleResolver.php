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

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;

/**
 * @internal
 */
final readonly class KeyTitleResolver implements KeyTitleResolverInterface
{
    public function __construct(
        private KeyConfigResolverInterface $keyConfigResolver,
        private ResolvedLabelProviderInterface $labelResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(int $keyId, string $language): ResolvedLabel
    {
        $keyConfig = $this->keyConfigResolver->getById($keyId);

        if (!$keyConfig instanceof KeyConfig) {
            return ResolvedLabel::none();
        }

        return $this->labelResolver->resolveTitle($keyConfig, $language);
    }
}
