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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use function array_map;
use function array_slice;
use function explode;
use function in_array;
use function strtolower;

/**
 * Rejects search input that addresses localized field languages the user may not view.
 *
 * @internal
 */
trait LocalizedFieldViewPermissionTrait
{
    /**
     * Checks the segments of a field path that can name a language. The first segment of a path is the name of a
     * field. In a relation path (`<relationField>:<Entity>.<field>`) the entity and the field behind the colon
     * are names as well. Only the segments after them can be a language (or a part of a field below it), so a
     * field or entity that is called like a language is not mistaken for one.
     *
     * @param string[] $allowedLanguages
     *
     * @throws ForbiddenException
     */
    private function assertFieldPathViewable(
        string $fieldPath,
        array $allowedLanguages,
        LocalizedFieldViewPermissionServiceInterface $permissionService,
    ): void {
        foreach (explode(':', $fieldPath) as $index => $pathPart) {
            $nameSegments = $index === 0 ? 1 : 2;
            foreach (array_slice(explode('.', $pathPart), $nameSegments) as $segment) {
                $this->assertLanguageViewable($segment, $allowedLanguages, $permissionService);
            }
        }
    }

    /**
     * @param string[] $allowedLanguages
     *
     * @throws ForbiddenException
     */
    private function assertLanguageViewable(
        ?string $language,
        array $allowedLanguages,
        LocalizedFieldViewPermissionServiceInterface $permissionService,
    ): void {
        if ($language === null || $language === '') {
            return;
        }

        $language = strtolower($language);
        $validLanguages = array_map(strtolower(...), $permissionService->getValidLanguages());
        if (!in_array($language, $validLanguages, true)) {
            return;
        }

        if (!in_array($language, array_map(strtolower(...), $allowedLanguages), true)) {
            throw $this->createLanguageForbiddenException();
        }
    }

    private function createLanguageForbiddenException(): ForbiddenException
    {
        return new ForbiddenException('Query references a localized field language you may not view');
    }
}
