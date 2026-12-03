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

namespace Pimcore\Bundle\StudioBackendBundle\Exception\Api;

use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Throwable;
use function sprintf;

/**
 * @internal
 */
final class NotWriteableException extends AbstractApiException
{
    public function __construct(string $type, ?string $message = null, ?Throwable $previous = null)
    {
        if ($message === null) {
            $message = sprintf(
                '%s is not writeable.',
                $type
            );
        }

        // a read-only refusal is a client error; a storage failure it wraps stays a server error
        parent::__construct(
            $previous === null
                ? HttpResponseCodes::UNPROCESSABLE_CONTENT->value
                : HttpResponseCodes::INTERNAL_SERVER_ERROR->value,
            $message,
            previous: $previous
        );
    }
}
