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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Perspective\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Icon\Service\IconServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\Widget\TreeContextPermissionsServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\WidgetValidationService;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;

/**
 * @internal
 */
final class WidgetValidationServiceTest extends Unit
{
    private const PQL = 'key like "car%"';

    private const PAGE_SIZE = 25;

    /**
     * @dataProvider optionalValuesProvider
     */
    public function testValidateWidgetConfigDataAcceptsOptionalValues(
        array $optionalData,
        ?string $expectedPql,
        ?int $expectedPageSize
    ): void {
        $configuration = $this->createService()->validateWidgetConfigData(
            [...$this->getRequiredData(), ...$optionalData]
        );

        $this->assertSame($expectedPql, $configuration->getPql());
        $this->assertSame($expectedPageSize, $configuration->getPageSize());
    }

    public static function optionalValuesProvider(): array
    {
        return [
            'both omitted' => [[], null, null],
            'pql omitted' => [['pageSize' => self::PAGE_SIZE], null, self::PAGE_SIZE],
            'page size omitted' => [['pql' => self::PQL], self::PQL, null],
            'both null' => [['pql' => null, 'pageSize' => null], null, null],
            'both set' => [['pql' => self::PQL, 'pageSize' => self::PAGE_SIZE], self::PQL, self::PAGE_SIZE],
        ];
    }

    private function getRequiredData(): array
    {
        return [
            'id' => 'widget_id',
            'name' => 'Cars',
            'icon' => ['type' => ElementIconTypes::NAME->value, 'value' => 'car'],
            'elementType' => ElementTypes::TYPE_DATA_OBJECT,
            'contextPermissions' => [],
            'rootFolder' => '/',
            'showRoot' => false,
        ];
    }

    private function createService(): WidgetValidationService
    {
        return new WidgetValidationService(
            $this->makeEmpty(TreeContextPermissionsServiceInterface::class, [
                'updatePermissions' => [],
            ]),
            $this->makeEmpty(ElementServiceInterface::class),
            $this->makeEmpty(IconServiceInterface::class, [
                'getIconForValue' => new ElementIcon(ElementIconTypes::NAME->value, 'car'),
            ]),
            $this->makeEmpty(SecurityServiceInterface::class),
            []
        );
    }
}
