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
     * Returns the first database error in the chain of the given error, for an API exception to keep as its previous
     * one. The errors around it are dropped: Symfony reads previous exceptions and may answer by their type.
     */
    private function databaseCause(Throwable $error): ?Throwable
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($this->isDatabaseError($cause)) {
                return $cause;
            }
        }

        return null;
    }
}
