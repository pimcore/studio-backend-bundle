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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\SliderAdapter;
use Pimcore\Model\DataObject\ClassDefinition\Data\Slider;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;

/**
 * @internal
 *
 * @see https://github.com/pimcore/platform-version/issues/868
 */
final class SliderAdapterTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testGetDataForSetterWithFloat(): void
    {
        $this->assertSame(10.0, $this->callAdapter(['slider' => 10.0]));
    }

    /**
     * @throws Exception
     */
    public function testGetDataForSetterWithInt(): void
    {
        $this->assertSame(10.0, $this->callAdapter(['slider' => 10]));
    }

    /**
     * Regression test for pimcore/platform-version#868: a stored classification store value
     * is loaded and sent back as a numeric string, which made the save fail with a TypeError.
     *
     * @throws Exception
     */
    public function testGetDataForSetterWithNumericString(): void
    {
        $this->assertSame(10.5, $this->callAdapter(['slider' => '10.5']));
    }

    /**
     * @throws Exception
     */
    public function testGetDataForSetterWithNull(): void
    {
        $this->assertNull($this->callAdapter(['slider' => null]));
    }

    /**
     * @throws Exception
     */
    public function testGetDataForSetterWithEmptyString(): void
    {
        $this->assertNull($this->callAdapter(['slider' => '']));
    }

    /**
     * A non-empty, non-numeric value keeps failing the validation — the same contract
     * as Slider::checkValidity() — instead of being silently cleared.
     *
     * @throws Exception
     */
    public function testGetDataForSetterRejectsNonNumericString(): void
    {
        $this->expectException(ValidationException::class);

        $this->callAdapter(['slider' => 'not-a-number']);
    }

    /**
     * @throws Exception
     */
    private function callAdapter(array $data): ?float
    {
        $fieldDefinition = new Slider();
        $fieldDefinition->setName('slider');

        return (new SliderAdapter())->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $fieldDefinition,
            'slider',
            $data,
            $this->makeEmpty(UserInterface::class)
        );
    }
}
