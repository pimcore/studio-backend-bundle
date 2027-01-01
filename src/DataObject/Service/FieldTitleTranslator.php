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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function strlen;

/**
 * @internal
 */
final readonly class FieldTitleTranslator implements FieldTitleTranslatorInterface
{
    public function __construct(
        private LabelLanguageResolverInterface $labelLanguageResolver,
        private TranslatorInterface $translator,
    ) {
    }

    public function translate(string $title): string
    {
        // Pimcore's translator throws instead of creating a missing key longer than 190 characters
        if (strlen($title) > 190) {
            return $title;
        }

        return $this->translator->trans(
            $title,
            [],
            TranslatorServiceInterface::DOMAIN,
            $this->labelLanguageResolver->getLabelLanguage() ?: null
        );
    }
}
