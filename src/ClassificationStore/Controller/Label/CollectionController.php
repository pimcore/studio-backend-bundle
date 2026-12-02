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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label;

use OpenApi\Attributes\Get;
use OpenApi\Attributes\JsonContent;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\EntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\IntParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\StringParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @internal
 */
final class CollectionController extends AbstractApiController
{
    private const string ROUTE = '/classification-store/labels/{entityType}/{entityId}';

    public function __construct(
        SerializerInterface $serializer,
        private readonly LabelServiceInterface $labelService,
    ) {
        parent::__construct($serializer);
    }

    /**
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     */
    #[Route(self::ROUTE, name: 'pimcore_studio_api_cs_label_collection', methods: ['GET'])]
    #[IsGranted(UserPermissions::CLASSIFICATION_STORE->value)]
    #[Get(
        path: self::PREFIX . self::ROUTE,
        operationId: 'classification_store_label_collection',
        description: 'classification_store_label_collection_description',
        summary: 'classification_store_label_collection_summary',
        tags: [Tags::ClassificationStore->value]
    )]
    #[StringParameter(
        name: 'entityType',
        example: 'key',
        description: 'One of store, collection, group, subgroup, key'
    )]
    #[IntParameter(name: 'entityId', example: 42, description: 'ID of the entity the labels address')]
    #[SuccessResponse(
        description: 'classification_store_label_collection_success_response',
        content: new JsonContent(ref: EntityLabels::class)
    )]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::NOT_FOUND,
    ])]
    public function getLabels(string $entityType, int $entityId): JsonResponse
    {
        return $this->jsonResponse($this->labelService->getLabels($entityType, $entityId));
    }
}
