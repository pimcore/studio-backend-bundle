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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Asset\SearchResult\AssetSearchResultItem;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\AssetPermissions as IndexAssetPermissions;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\ElementLockServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\AssetPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Hydrator\Asset\PermissionsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Hydrator\AssetHydrator;
use Pimcore\Bundle\StudioBackendBundle\Icon\Service\IconServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;

/**
 * @internal
 */
final class AssetHydratorTest extends Unit
{
    public function testMetadataIsWithheldWithoutViewPermission(): void
    {
        $asset = $this->createHydrator()->hydrate($this->createItem(false));

        $this->assertSame([], $asset->getMetadata());
        $this->assertFalse($asset->getHasMetadata());
    }

    public function testMetadataIsKeptWithViewPermission(): void
    {
        $asset = $this->createHydrator()->hydrate($this->createItem(true));

        $this->assertCount(1, $asset->getMetadata());
        $this->assertTrue($asset->getHasMetadata());
    }

    private function createItem(bool $view): AssetSearchResultItem
    {
        $permissions = new IndexAssetPermissions();
        $permissions->setList(true);
        $permissions->setView($view);

        return (new AssetSearchResultItem())
            ->setId(5)
            ->setParentId(1)
            ->setType('document')
            ->setKey('contract.txt')
            ->setPath('/hr/')
            ->setFullPath('/hr/contract.txt')
            ->setMimeType('text/plain')
            ->setFileSize(10)
            ->setUserOwner(1)
            ->setUserModification(1)
            ->setLocked(null)
            ->setMetaData([['name' => 'title', 'language' => null, 'data' => 'value']])
            ->setCreationDate(1)
            ->setModificationDate(1)
            ->setHasWorkflowWithPermissions(false)
            ->setHasChildren(false)
            ->setSearchIndexData([])
            ->setPermissions($permissions);
    }

    private function createHydrator(): AssetHydrator
    {
        return new AssetHydrator(
            $this->makeEmpty(ElementLockServiceInterface::class, ['isElementLocked' => false]),
            $this->makeEmpty(IconServiceInterface::class, [
                'getIconForAsset' => new ElementIcon('name', 'x'),
            ]),
            $this->makeEmpty(PermissionsHydratorInterface::class, [
                'hydrate' => new AssetPermissions(),
            ]),
        );
    }
}
