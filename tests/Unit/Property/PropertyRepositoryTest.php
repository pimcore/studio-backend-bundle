<?php
declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Property;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Property\Predefined\PredefinedResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\Property\Repository\PropertyRepository;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document;
use Pimcore\Model\Property;
use Pimcore\Model\UserInterface;

final class PropertyRepositoryTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testNewUnviewableTargetIsRejected(): void
    {
        $document = $this->getHost([]);
        $repository = $this->getRepository(true);

        $this->expectException(ForbiddenException::class);
        try {
            $repository->updateElementProperties($document, $this->payload('document', 7));
        } finally {
            $this->assertSame([], $document->getProperties());
        }
    }

    /**
     * @throws Exception
     */
    public function testUnchangedUnviewableTargetIsAccepted(): void
    {
        $existing = new Property();
        $existing->setName('rel');
        $existing->setType('document');
        $existing->setData($this->getTarget(7));
        $document = $this->getHost(['rel' => $existing]);

        $this->getRepository(true)->updateElementProperties($document, $this->payload('document', 7));

        $this->assertArrayHasKey('rel', $document->getProperties());
    }

    /**
     * @throws Exception
     */
    public function testSameTargetUnderDifferentKeyIsRejected(): void
    {
        $existing = new Property();
        $existing->setName('foo');
        $existing->setType('document');
        $existing->setData($this->getTarget(7));
        $document = $this->getHost(['foo' => $existing]);

        $payload = ['properties' => [
            ['key' => 'foo', 'type' => 'document', 'data' => 7, 'inheritable' => false],
            ['key' => 'bar', 'type' => 'document', 'data' => 7, 'inheritable' => false],
        ]];

        $this->expectException(ForbiddenException::class);
        $this->getRepository(true)->updateElementProperties($document, $payload);
    }

    /**
     * @throws Exception
     */
    public function testViewableTargetIsAccepted(): void
    {
        $document = $this->getHost([]);

        $this->getRepository(false)->updateElementProperties($document, $this->payload('document', 7));

        $this->assertArrayHasKey('rel', $document->getProperties());
    }

    /**
     * @throws Exception
     */
    public function testTextPropertyNeedsNoCheck(): void
    {
        $document = $this->getHost([]);

        $this->getRepository(true)->updateElementProperties($document, $this->payload('text', 'hello'));

        $this->assertArrayHasKey('rel', $document->getProperties());
    }

    private function payload(string $type, mixed $data): array
    {
        return ['properties' => [
            ['key' => 'rel', 'type' => $type, 'data' => $data, 'inheritable' => false],
        ]];
    }

    private function getTarget(int $id): Document
    {
        $target = new Document();
        $target->setId($id);

        return $target;
    }

    private function getHost(array $properties): Document
    {
        $document = new Document();
        $document->setId(100);
        $document->setProperties($properties);

        return $document;
    }

    /**
     * @throws Exception
     */
    private function getRepository(bool $deny): PropertyRepository
    {
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            'hasElementPermission' => function () use ($deny): void {
                if ($deny) {
                    throw new ForbiddenException();
                }
            },
        ]);
        $resolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => fn (string $type, int $id) => $this->getTarget($id),
        ]);

        return new PropertyRepository(
            $this->makeEmpty(FilterMapperServiceInterface::class),
            $this->makeEmpty(PredefinedResolverInterface::class),
            $this->makeEmpty(ListingFilterInterface::class),
            $security,
            $resolver
        );
    }
}
