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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The upstream sync keeps both sides' signatures: upstream's $applyRemoteChanges on updateEditableData and
 * our explicit user on getDetailValue, on the interface and its implementation alike.
 */
final class DataServiceSignatureTest extends Unit
{
    public function testAC2InterfaceAndImplementationKeepApplyRemoteChangesOnUpdateEditableData(): void
    {
        foreach ([DataServiceInterface::class, DataService::class] as $class) {
            $parameters = (new ReflectionMethod($class, 'updateEditableData'))->getParameters();
            $last = end($parameters);

            $this->assertSame('applyRemoteChanges', $last->getName(), $class);
            $this->assertTrue($last->isDefaultValueAvailable(), $class);
            $this->assertTrue($last->getDefaultValue(), $class);
            $type = $last->getType();
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            $this->assertSame('bool', $type->getName(), $class);
            $this->assertSame('user', $parameters[2]->getName(), $class);
        }
    }

    public function testAC2InterfaceAndImplementationKeepTheExplicitUserOnGetDetailValue(): void
    {
        foreach ([DataServiceInterface::class, DataService::class] as $class) {
            $user = null;
            foreach ((new ReflectionMethod($class, 'getDetailValue'))->getParameters() as $parameter) {
                if ($parameter->getName() === 'user') {
                    $user = $parameter;
                }
            }

            $this->assertNotNull($user, $class);
            $type = $user->getType();
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            $this->assertSame(UserInterface::class, $type->getName(), $class);
            $this->assertTrue($type->allowsNull(), $class);
            $this->assertNull($user->getDefaultValue(), $class);
        }
    }

    public function testAC2InterfaceIsNotMarkedInternal(): void
    {
        $docComment = (string) (new ReflectionClass(DataServiceInterface::class))->getDocComment();

        $this->assertStringNotContainsString('@internal', $docComment);
    }
}
