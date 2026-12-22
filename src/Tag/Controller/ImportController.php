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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Controller;

use OpenApi\Attributes\JsonContent;
use OpenApi\Attributes\Post;
use Pimcore\Bundle\StudioBackendBundle\Asset\Attribute\Property\FileUpload;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Request\MultipartFormDataRequestBody;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\StudioBackendBundle\Tag\Schema\TagImportResult;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagFileCodecInterface;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagTransferServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @internal
 */
final class ImportController extends AbstractApiController
{
    private const string ROUTE = '/tags/import';

    public function __construct(
        SerializerInterface $serializer,
        private readonly TagTransferServiceInterface $tagTransferService,
    ) {
        parent::__construct($serializer);
    }

    /**
     * @throws ElementSavingFailedException|InvalidArgumentException|MaxFileSizeExceededException
     */
    #[Route(self::ROUTE, name: 'pimcore_studio_api_import_tags', methods: ['POST'], priority: 10)]
    #[IsGranted(UserPermissions::TAGS_CONFIGURATION->value)]
    #[Post(
        path: self::PREFIX . self::ROUTE,
        operationId: 'tag_import_tree',
        description: 'tag_import_tree_description',
        summary: 'tag_import_tree_summary',
        tags: [Tags::Tags->name]
    )]
    #[MultipartFormDataRequestBody(
        [
            new FileUpload(description: 'Tag export JSON file to upload'),
        ],
        ['file']
    )]
    #[SuccessResponse(
        description: 'tag_import_tree_success_response',
        content: new JsonContent(ref: TagImportResult::class)
    )]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::MAX_FILE_SIZE_EXCEEDED,
        HttpResponseCodes::UNPROCESSABLE_CONTENT,
        HttpResponseCodes::INTERNAL_SERVER_ERROR,
    ])]
    public function importTags(#[MapUploadedFile] UploadedFile $file): JsonResponse
    {
        // Checked here as well as in the codec, so that a file that is too large is never read into memory.
        if ($file->getSize() > TagFileCodecInterface::MAX_FILE_SIZE) {
            throw new MaxFileSizeExceededException(TagFileCodecInterface::MAX_FILE_SIZE);
        }

        return $this->jsonResponse($this->tagTransferService->importTags($file->getContent()));
    }
}
