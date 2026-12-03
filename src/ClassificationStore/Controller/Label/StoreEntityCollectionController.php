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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabelsParameters;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreEntityLabelServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\IntParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\StringParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Query\TextFieldParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @internal
 */
final class StoreEntityCollectionController extends AbstractApiController
{
    private const string ROUTE = '/classification-store/labels/stores/{storeId}/entities/{entityType}';

    public function __construct(
        SerializerInterface $serializer,
        private readonly StoreEntityLabelServiceInterface $storeEntityLabelService,
    ) {
        parent::__construct($serializer);
    }

    /**
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     */
    #[Route(
        self::ROUTE,
        name: 'pimcore_studio_api_cs_label_store_entities',
        methods: ['GET'],
        priority: 10
    )]
    #[IsGranted(UserPermissions::CLASSIFICATION_STORE->value)]
    #[Get(
        path: self::PREFIX . self::ROUTE,
        operationId: 'classification_store_label_store_entities',
        description: 'classification_store_label_store_entities_description',
        summary: 'classification_store_label_store_entities_summary',
        tags: [Tags::ClassificationStore->value]
    )]
    #[IntParameter(name: 'storeId', example: 1, description: 'ID of the store the entities belong to')]
    #[StringParameter(
        name: 'entityType',
        example: 'key',
        description: 'One of collection, group, subgroup, key'
    )]
    #[TextFieldParameter(
        name: 'entityIds',
        description: 'Comma-separated ids of the entities on the page, at most 500',
        required: false,
        example: '1,2,3'
    )]
    #[SuccessResponse(
        description: 'classification_store_label_store_entities_success_response',
        content: new JsonContent(ref: StoreEntityLabels::class)
    )]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::NOT_FOUND,
    ])]
    public function getStoreEntityLabels(
        int $storeId,
        string $entityType,
        #[MapQueryString] StoreEntityLabelsParameters $parameters = new StoreEntityLabelsParameters(),
    ): JsonResponse {
        return $this->jsonResponse(
            $this->storeEntityLabelService->getEntityLabels($storeId, $entityType, $parameters)
        );
    }
}
