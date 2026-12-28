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

use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use function array_map;
use function array_slice;
use function count;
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
     * The user the query runs for: asynchronous callers (folder export, batch edit) set their executing user on
     * the query and have no request user, so the query comes first.
     *
     * @throws UserNotFoundException
     */
    private function resolveQueryUser(QueryInterface $query, SecurityServiceInterface $securityService): UserInterface
    {
        return $query->getSearch()->getUser() ?? $securityService->getCurrentUser();
    }

    /**
     * Checks the segments of a field path that can name a language.
     *
     * The first segment of a path is the name of a field. In a relation path
     * (`<relationField>:<Entity>.<field>`) the entity behind the colon is a name as well. A language follows its
     * field directly (`<field>.<language>`). The path of an object brick attribute is
     * `<field>.<brick>.<attribute>`, so its three segments are names and only a language behind them counts.
     * A field, brick or attribute that is called like a language is therefore not mistaken for one.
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
            $segments = explode('.', $pathPart);
            if ($index > 0) {
                array_shift($segments);
            }

            foreach ($this->getLanguagePositionSegments($segments, $permissionService) as $segment) {
                $this->assertLanguageViewable($segment, $allowedLanguages, $permissionService);
            }
        }
    }

    /**
     * @param string[] $segments
     *
     * @return string[]
     */
    private function getLanguagePositionSegments(
        array $segments,
        LocalizedFieldViewPermissionServiceInterface $permissionService
    ): array {
        // `<field>.<brick>.<attribute>`: a second segment that is no language makes the path a brick path.
        // A second segment that is a language keeps every segment behind the field under check.
        $namePrefix = count($segments) >= 3 && !$this->isConfiguredLanguage($segments[1], $permissionService) ? 3 : 1;

        return array_slice($segments, $namePrefix);
    }

    private function isConfiguredLanguage(
        string $segment,
        LocalizedFieldViewPermissionServiceInterface $permissionService
    ): bool {
        return in_array(
            strtolower($segment),
            array_map(strtolower(...), $permissionService->getValidLanguages()),
            true
        );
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

        if (!$this->isConfiguredLanguage($language, $permissionService)) {
            return;
        }

        $language = strtolower($language);

        if (!in_array($language, array_map(strtolower(...), $allowedLanguages), true)) {
            throw $this->createLanguageForbiddenException();
        }
    }

    private function createLanguageForbiddenException(): ForbiddenException
    {
        return new ForbiddenException('Query references a localized field language you may not view');
    }
}
