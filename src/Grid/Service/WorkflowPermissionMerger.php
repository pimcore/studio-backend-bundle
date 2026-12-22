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

namespace Pimcore\Bundle\StudioBackendBundle\Grid\Service;

use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\AssetPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentPermissions;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\Permissions;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Workflow\Manager;
use function in_array;

/**
 * @internal
 */
final readonly class WorkflowPermissionMerger implements WorkflowPermissionMergerInterface
{
    private const array WORKFLOW_PERMISSION_TYPES = [
        'save',
        'publish',
        'unpublish',
        'delete',
        'view',
        'rename',
        'settings',
        'versions',
        'properties',
    ];

    public function __construct(
        private Manager $workflowManager
    ) {
    }

    public function mergeWorkflowPermissions(Permissions $permissions, ElementInterface $element): Permissions
    {
        // the rule the write endpoints enforce, evaluated once for all permission types
        $denied = $this->workflowManager->getDeniedActionsInWorkflow($element, self::WORKFLOW_PERMISSION_TYPES);

        if (!in_array(true, $denied, true)) {
            return $permissions;
        }

        $view = $permissions->isView() && !$denied['view'];
        $publish = $permissions->isPublish() && !$denied['publish'];
        $delete = $permissions->isDelete() && !$denied['delete'];
        $rename = $permissions->isRename() && !$denied['rename'];
        $settings = $permissions->isSettings() && !$denied['settings'];
        $versions = $permissions->isVersions() && !$denied['versions'];
        $properties = $permissions->isProperties() && !$denied['properties'];

        return match (true) {
            $permissions instanceof DataObjectPermissions => new DataObjectPermissions(
                save: $permissions->isSave() && !$denied['save'],
                unpublish: $permissions->isUnpublish() && !$denied['unpublish'],
                localizedEdit: $permissions->getLocalizedEdit(),
                localizedView: $permissions->getLocalizedView(),
                list: $permissions->isList(),
                view: $view,
                publish: $publish,
                delete: $delete,
                rename: $rename,
                create: $permissions->isCreate(),
                settings: $settings,
                versions: $versions,
                properties: $properties,
            ),
            $permissions instanceof DocumentPermissions => new DocumentPermissions(
                save: $permissions->isSave() && !$denied['save'],
                unpublish: $permissions->isUnpublish() && !$denied['unpublish'],
                list: $permissions->isList(),
                view: $view,
                publish: $publish,
                delete: $delete,
                rename: $rename,
                create: $permissions->isCreate(),
                settings: $settings,
                versions: $versions,
                properties: $properties,
            ),
            $permissions instanceof AssetPermissions => new AssetPermissions(
                list: $permissions->isList(),
                view: $view,
                publish: $publish,
                delete: $delete,
                rename: $rename,
                create: $permissions->isCreate(),
                settings: $settings,
                versions: $versions,
                properties: $properties,
            ),
            default => new Permissions(
                list: $permissions->isList(),
                view: $view,
                publish: $publish,
                delete: $delete,
                rename: $rename,
                create: $permissions->isCreate(),
                settings: $settings,
                versions: $versions,
                properties: $properties,
            ),
        };
    }
}
