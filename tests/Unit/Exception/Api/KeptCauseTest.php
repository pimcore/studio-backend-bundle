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

use Codeception\Test\Unit;
use PDOException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AbstractApiException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementDeletingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementDeletionFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ThumbnailResizingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\TransformerException;

/**
 * @internal
 */
final class KeptCauseTest extends Unit
{
    public function testExceptionKeepsTheGivenCause(): void
    {
        $cause = new PDOException('SQLSTATE[HY000]: General error');
        $exceptions = [
            new ElementDeletingFailedException(1, $cause->getMessage(), $cause),
            new ElementDeletionFailedException(1, 'object', $cause->getMessage(), $cause),
            new ElementPublishingFailedException(1, $cause->getMessage(), $cause),
            new ThumbnailResizingFailedException($cause->getMessage(), $cause),
            new TransformerException('twig', $cause->getMessage(), $cause),
        ];

        foreach ($exceptions as $exception) {
            $this->assertInstanceOf(AbstractApiException::class, $exception);
            $this->assertSame($cause, $exception->getPrevious(), $exception::class);
        }
    }
}
