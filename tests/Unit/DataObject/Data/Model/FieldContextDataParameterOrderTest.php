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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Model;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\QualifiedValue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use function array_key_last;
use function array_map;

/**
 * The user was added to the constructor after upstream's parameters, so positional callers of upstream's
 * order keep working.
 *
 * @internal
 */
final class FieldContextDataParameterOrderTest extends Unit
{
    public function testAC4TheUserIsTheLastConstructorParameter(): void
    {
        $parameters = (new ReflectionMethod(FieldContextData::class, '__construct'))->getParameters();
        $names = array_map(static fn ($parameter) => $parameter->getName(), $parameters);

        $this->assertSame('user', $names[array_key_last($names)]);
        $this->assertSame('classificationStoreValue', $names[array_key_last($names) - 1]);
    }

    public function testAC4PositionalArgumentsInUpstreamOrderReachTheClassificationStoreValue(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $context = new FieldContextData(
            $this->makeEmpty(Classificationstore::class),
            'en',
            10,
            100,
            [],
            false,
            'attributes',
            null,
            true,
            new QualifiedValue('entry-value', 'metric'),
            $user,
        );

        $this->assertSame('entry-value', $context->getFieldValueFromContextObject('attributes'));
        $this->assertSame($user, $context->getUser());
        $this->assertSame('entry-value', $context->withUser(null)->getFieldValueFromContextObject('attributes'));
    }
}
