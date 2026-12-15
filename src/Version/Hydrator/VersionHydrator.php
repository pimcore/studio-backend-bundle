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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Hydrator;

use Pimcore\Bundle\StudioBackendBundle\Version\Schema\Version;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\VersionUser;
use Pimcore\Model\Version as PimcoreVersion;

/**
 * @internal
 */
final class VersionHydrator implements VersionHydratorInterface
{
    public function hydrate(
        PimcoreVersion $version,
        array $scheduledTasks,
        int $elementVersionCount,
        ?int $elementModificationDate,
        bool $isDraft = false
    ): Version {
        $user = new VersionUser();
        if ($version->getUser()) {
            $user = new VersionUser(
                $version->getUser()->getId(),
                $version->getUser()->getName()
            );
        }

        $versionId = $version->getId();
        $versionCount = $version->getVersionCount();
        $versionDate = $version->getDate();
        $isPublished = false;
        if ($elementVersionCount === $versionCount && $elementModificationDate === $versionDate) {
            $isPublished = true;
        }

        return new Version(
            id: $versionId,
            cid: $version->getCid(),
            ctype: $version->getCtype(),
            note: $version->getNote(),
            date: $versionDate,
            public: $version->isPublic(),
            published: $isPublished,
            versionCount: $versionCount,
            autosave: $version->isAutoSave(),
            user: $user,
            scheduled: $scheduledTasks[$versionId] ?? null,
            coauthorType: $version->getCoauthorType(),
            coauthor: $version->getCoauthor(),
            draft: $isDraft
        );
    }
}
