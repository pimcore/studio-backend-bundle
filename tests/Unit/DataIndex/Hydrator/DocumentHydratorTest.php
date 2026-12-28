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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Document\SearchResult\SearchResultItem\Page;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\DocumentPermissions as IndexDocumentPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Hydrator\DocumentHydrator;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentPermissions;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\HydratorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;

/**
 * @internal
 */
final class DocumentHydratorTest extends Unit
{
    public function testTitleAndDescriptionAreWithheldWithoutViewPermission(): void
    {
        $page = $this->createHydrator()->hydrate($this->createItem(false));

        $this->assertEmpty($page->getTitle());
        $this->assertEmpty($page->getDescription());
    }

    public function testTitleAndDescriptionAreKeptWithViewPermission(): void
    {
        $page = $this->createHydrator()->hydrate($this->createItem(true));

        $this->assertSame('Some title', $page->getTitle());
        $this->assertSame('Some description', $page->getDescription());
    }

    private function createItem(bool $view): Page
    {
        $permissions = new IndexDocumentPermissions();
        $permissions->setList(true);
        $permissions->setView($view);

        $page = new Page();
        $page->setTitle('Some title')->setDescription('Some description');
        $page->setSearchIndexData([]);
        $page->setPermissions($permissions);

        return $page;
    }

    private function createHydrator(): DocumentHydrator
    {
        $base = [
            '/docs/page', true, 'page', 'page', 0, false, false, new DocumentPermissions(),
            3, 1, '/docs/', new ElementIcon('name', 'x'), 1, 1, null, false, 1, 1, false, false,
        ];

        return new DocumentHydrator(
            $this->makeEmpty(HydratorServiceInterface::class, ['getBaseDocumentData' => $base])
        );
    }
}
