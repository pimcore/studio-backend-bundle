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

namespace Pimcore\Bundle\StudioBackendBundle\Util\Trait;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DBALException;
use PDOException;
use Throwable;

/**
 * @internal
 */
trait DatabaseErrorTrait
{
    private function isDatabaseError(Throwable $error): bool
    {
        return $error instanceof DBALException
            || $error instanceof DriverException
            || $error instanceof PDOException;
    }

    /**
     * Returns the error if it is or wraps a database error, so an API exception can keep it as its previous one.
     * Any other error gives null: Symfony reads previous exceptions and may answer by their type.
     */
    private function databaseCause(Throwable $error): ?Throwable
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($this->isDatabaseError($cause)) {
                return $error;
            }
        }

        return null;
    }
}
