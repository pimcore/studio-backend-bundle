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
use function in_array;
use function preg_split;
use function strtolower;

/**
 * Rejects search input that addresses localized field languages the user may not view.
 *
 * @internal
 */
trait LocalizedFieldViewPermissionTrait
{
    /**
     * @param string[] $allowedLanguages
     *
     * @throws ForbiddenException
     */
    private function assertFieldPathViewable(
        string $fieldPath,
        array $allowedLanguages,
        LocalizedFieldViewPermissionServiceInterface $permissionService,
    ): void {
        $segments = preg_split('/[.:]/', $fieldPath);
        if ($segments === false) {
            throw $this->createLanguageForbiddenException();
        }

        foreach ($segments as $segment) {
            $this->assertLanguageViewable($segment, $allowedLanguages, $permissionService);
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
