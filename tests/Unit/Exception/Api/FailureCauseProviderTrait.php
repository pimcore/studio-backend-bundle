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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Exception\Api;

use Exception;
use PDOException;
use Pimcore\Model\Element\ValidationException;
use RuntimeException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * What can fail a save, and which exception the API exception keeps as its previous one: a validation refusal or
 * the database error itself. Symfony's firewall and the API subscriber answer other previous exceptions by their
 * type, which would change the response.
 *
 * @internal
 */
trait FailureCauseProviderTrait
{
    /**
     * @return array<string, array{Exception, ?Exception}>
     */
    public static function failureCauses(): array
    {
        $refusal = new ValidationException('Empty mandatory field [ name ]');
        $databaseError = new PDOException('SQLSTATE[HY000]: General error');

        return [
            'validation refusal' => [$refusal, $refusal],
            'database error' => [$databaseError, $databaseError],
            'wrapped database error' => [new RuntimeException('Save failed', previous: $databaseError), $databaseError],
            'access denied around a database error' => [
                new AccessDeniedException('Record locked', $databaseError),
                $databaseError,
            ],
            'authentication around a database error' => [
                new AuthenticationException('Nope', previous: $databaseError),
                $databaseError,
            ],
            'any other failure' => [new RuntimeException('Connection lost'), null],
            'access denied' => [new AccessDeniedException('Nope'), null],
            'authentication' => [new AuthenticationException('Nope'), null],
            'Symfony validator' => [new ValidationFailedException(null, new ConstraintViolationList()), null],
        ];
    }
}
