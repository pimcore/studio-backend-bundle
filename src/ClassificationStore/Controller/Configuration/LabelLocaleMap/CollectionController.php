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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Configuration\LabelLocaleMap;

use OpenApi\Attributes\Get;
use OpenApi\Attributes\JsonContent;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMap;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelLocaleMapServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\IntParameter;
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
    private const string ROUTE = '/classification-store/configuration/stores/{storeId}/label-locale-map';

    public function __construct(
        SerializerInterface $serializer,
        private readonly LabelLocaleMapServiceInterface $labelLocaleMapService,
    ) {
        parent::__construct($serializer);
    }

    /**
     * @throws NotFoundException
     * @throws DatabaseException
     */
    #[Route(self::ROUTE, name: 'pimcore_studio_api_cs_configuration_label_locale_map_collection', methods: ['GET'])]
    #[IsGranted(UserPermissions::CLASSIFICATION_STORE->value)]
    #[Get(
        path: self::PREFIX . self::ROUTE,
        operationId: 'classification_store_configuration_label_locale_map_collection',
        description: 'classification_store_configuration_label_locale_map_collection_description',
        summary: 'classification_store_configuration_label_locale_map_collection_summary',
        tags: [Tags::ClassificationStore->value]
    )]
    #[IntParameter(name: 'storeId', example: 1, description: 'ID of the store to read the locale map of')]
    #[SuccessResponse(
        description: 'classification_store_configuration_label_locale_map_collection_success_response',
        content: new JsonContent(ref: LabelLocaleMap::class)
    )]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::NOT_FOUND,
    ])]
    public function getLabelLocaleMap(int $storeId): JsonResponse
    {
        return $this->jsonResponse($this->labelLocaleMapService->getMap($storeId));
    }
}
