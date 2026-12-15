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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Version\MappedParameter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Version\MappedParameter\UpdateVersionParameter;
use ReflectionClass;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use function array_map;

/**
 * `PUT /versions/{id}` changes the public flag and the note only: the version coauthor is set by the server.
 *
 * @internal
 */
final class UpdateVersionParameterTest extends Unit
{
    private ValidatorInterface $validator;

    protected function _before(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testParameterWithBothFieldsIsValid(): void
    {
        $violations = $this->validator->validate(new UpdateVersionParameter(public: true, note: 'a note'));

        $this->assertCount(0, $violations);
    }

    public function testParameterCarriesNoCoauthorField(): void
    {
        $constructor = (new ReflectionClass(UpdateVersionParameter::class))->getConstructor();
        $names = array_map(static fn ($parameter): string => $parameter->getName(), $constructor->getParameters());

        $this->assertSame(['public', 'note'], $names);
    }
}
