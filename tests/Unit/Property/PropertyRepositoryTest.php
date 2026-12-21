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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Property;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Property\Predefined\PredefinedResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\Property\Repository\PropertyRepository;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document;
use Pimcore\Model\Property;
use Pimcore\Model\User;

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
    public function testUnlistableTargetIsReportedAsNotFound(): void
    {
        $document = $this->getHost([]);

        $this->expectException(NotFoundException::class);
        $this->getRepository(true, false)->updateElementProperties($document, $this->payload('document', 7));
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

    /**
     * @throws Exception
     */
    private function getTarget(int $id, bool $viewable = true, bool $listable = true): Document
    {
        $target = $this->make(Document::class, [
            'isAllowed' => fn (string $type, ?User $user = null): bool => match ($type) {
                'view' => $viewable,
                'list' => $listable,
                default => false,
            },
        ]);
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
    private function getRepository(bool $deny, bool $listable = true): PropertyRepository
    {
        // the target's own Element::isAllowed() decides, like the property response does
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => new User(),
        ]);
        $resolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => fn (string $type, int $id) => $this->getTarget($id, !$deny, $listable),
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
