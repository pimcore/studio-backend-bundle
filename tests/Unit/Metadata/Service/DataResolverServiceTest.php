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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\DataDenormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceService;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class DataResolverServiceTest extends Unit
{
    /**
     * A patch entry carries no or any type; the adapter gets the type of the metadata it writes.
     *
     * @dataProvider patchEntries
     *
     * @throws Exception
     */
    public function testDenormalizeDataHandsTheMetadataTypeToTheAdapter(array $entry): void
    {
        $received = null;
        $adapter = $this->makeEmpty(DataDenormalizerInterface::class, [
            'denormalize' => static function (array $customMetadata) use (&$received): void {
                $received = $customMetadata;
            },
        ]);
        $service = new DataResolverServiceService(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['getDenormalizerAdapter' => $adapter])
        );

        $service->denormalizeData($entry, $this->makeEmpty(UserInterface::class), 'object');

        $this->assertSame('object', $received['type']);
        $this->assertSame($entry['data'], $received['data']);
    }

    public static function patchEntries(): array
    {
        return [
            'without type' => [['name' => 'car', 'data' => ['id' => 13, 'type' => 'object']]],
            'with another type' => [['name' => 'car', 'type' => 'asset', 'data' => null]],
        ];
    }
}
