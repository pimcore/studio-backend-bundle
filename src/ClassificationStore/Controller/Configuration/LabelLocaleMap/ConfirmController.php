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

use OpenApi\Attributes\JsonContent;
use OpenApi\Attributes\Put;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMap;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapConfirm;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelLocaleMapServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\IntParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Request\ReferenceRequestBody;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @internal
 */
final class ConfirmController extends AbstractApiController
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
     * @throws InvalidArgumentException
     * @throws DatabaseException
     */
    #[Route(self::ROUTE, name: 'pimcore_studio_api_cs_configuration_label_locale_map_confirm', methods: ['PUT'])]
    #[IsGranted(UserPermissions::CLASSIFICATION_STORE->value)]
    #[Put(
        path: self::PREFIX . self::ROUTE,
        operationId: 'classification_store_configuration_label_locale_map_confirm',
        description: 'classification_store_configuration_label_locale_map_confirm_description',
        summary: 'classification_store_configuration_label_locale_map_confirm_summary',
        tags: [Tags::ClassificationStore->value]
    )]
    #[IntParameter(name: 'storeId', example: 1, description: 'ID of the store to confirm the column for')]
    #[ReferenceRequestBody(LabelLocaleMapConfirm::class)]
    #[SuccessResponse(
        description: 'classification_store_configuration_label_locale_map_confirm_success_response',
        content: new JsonContent(ref: LabelLocaleMap::class)
    )]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::NOT_FOUND,
    ])]
    public function confirmLabelColumn(
        int $storeId,
        #[MapRequestPayload] LabelLocaleMapConfirm $parameters
    ): JsonResponse {
        return $this->jsonResponse($this->labelLocaleMapService->confirm($storeId, $parameters));
    }
}
