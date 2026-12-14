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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\OpenApi\Attribute\Request;

use Codeception\Test\Unit;
use OpenApi\Attributes\Items;
use OpenApi\Attributes\JsonContent;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\RequestBody;
use Pimcore\Bundle\StudioBackendBundle\Asset\Attribute\Request\PatchAssetRequestBody;
use Pimcore\Bundle\StudioBackendBundle\Asset\Attribute\Request\UpdateAssetRequestBody;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Attribute\Request\PatchDataObjectRequestBody;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Attribute\Request\UpdateDataObjectRequestBody;
use Pimcore\Bundle\StudioBackendBundle\Document\Attribute\Request\UpdateDocumentRequestBody;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\UpdateVersion;
use ReflectionClass;
use function array_map;
use function in_array;
use function is_array;

/**
 * The version coauthor is set by the server: the element save requests and the version update do not offer it.
 *
 * @internal
 */
final class ElementSaveRequestBodiesTest extends Unit
{
    /**
     * @return array<string, array{RequestBody}>
     */
    private static function requestBodies(): array
    {
        return [
            'asset patch' => [new PatchAssetRequestBody()],
            'asset update' => [new UpdateAssetRequestBody()],
            'data object patch' => [new PatchDataObjectRequestBody()],
            'data object update' => [new UpdateDataObjectRequestBody()],
            'document update' => [new UpdateDocumentRequestBody()],
        ];
    }

    public function testNoElementSaveRequestBodyOffersACoauthor(): void
    {
        foreach (self::requestBodies() as $name => [$requestBody]) {
            $names = $this->savedFieldNames($requestBody);

            $this->assertNotSame([], $names, $name . ' lists no properties at all');
            $this->assertNotContains('coauthorType', $names, $name);
            $this->assertNotContains('coauthor', $names, $name);
        }
    }

    public function testTheElementSaveRequestBodiesStillOfferTheirOtherProperties(): void
    {
        $this->assertTrue(in_array('key', $this->savedFieldNames(new UpdateAssetRequestBody()), true));
        $this->assertTrue(in_array('task', $this->savedFieldNames(new PatchDataObjectRequestBody()), true));
    }

    public function testTheVersionUpdateSchemaOffersNoCoauthor(): void
    {
        $constructor = (new ReflectionClass(UpdateVersion::class))->getConstructor();
        $names = array_map(static fn ($parameter): string => $parameter->getName(), $constructor->getParameters());

        $this->assertSame(['public', 'note'], $names);
    }

    /**
     * @return list<string> the properties a client may send inside `data`
     */
    private function savedFieldNames(RequestBody $requestBody): array
    {
        // the attribute keeps its nested annotations unmerged until the document is generated
        $content = $requestBody->_unmerged[0] ?? null;
        $this->assertInstanceOf(JsonContent::class, $content);

        foreach ($content->properties as $property) {
            if ($property->property !== 'data') {
                continue;
            }

            $properties = $property->items instanceof Items ? $property->items->properties : $property->properties;

            return is_array($properties)
                ? array_map(static fn (Property $field): string => (string)$field->property, $properties)
                : [];
        }

        return [];
    }
}
