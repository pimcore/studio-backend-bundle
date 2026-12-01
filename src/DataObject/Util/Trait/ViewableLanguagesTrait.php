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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait;

use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function array_values;

/**
 * @internal
 */
trait ViewableLanguagesTrait
{
    /**
     * @return list<string>|null
     */
    private function getViewableLanguages(
        LanguageServiceInterface $languageService,
        ElementInterface $element,
        UserInterface $user
    ): ?array {
        if (!$element instanceof Concrete) {
            return null;
        }

        // a classification store follows its own language rule (the language independent value counts as a language)
        $languages = $this->hasClassificationStore($element)
            ? $languageService->getUserAllowedLanguagesWithLanguageIndependentValue(
                $element,
                $user,
                ElementPermissions::LANGUAGE_VIEW_PERMISSIONS
            )
            : $languageService->getUserAllowedLanguages(
                $element,
                $user,
                ElementPermissions::LANGUAGE_VIEW_PERMISSIONS
            );

        return array_values($languages);
    }

    private function hasClassificationStore(Concrete $element): bool
    {
        foreach ($element->getClass()->getFieldDefinitions() as $definition) {
            if ($definition instanceof Classificationstore) {
                return true;
            }
        }

        return false;
    }
}
