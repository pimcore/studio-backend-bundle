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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data;

use Closure;
use Pimcore\Model\Element\ValidationException;
use function is_array;
use function is_scalar;
use function sprintf;

/**
 * @internal
 */
final class TargetRefusalService implements TargetRefusalServiceInterface
{
    private bool $refuses = true;

    public function refuse(string $fieldName, mixed $target): void
    {
        if (!$this->refuses) {
            return;
        }

        $id = is_array($target) ? ($target['id'] ?? null) : null;

        // The message does not say why, e.g. whether an element with this ID exists.
        throw new ValidationException(sprintf(
            '%s of field "%s" cannot be stored',
            is_scalar($id) ? 'The target with ID ' . $id : 'The value ' . json_encode($target),
            $fieldName
        ));
    }

    public function runWithoutRefusal(Closure $callback): void
    {
        $previous = $this->refuses;
        $this->refuses = false;

        try {
            $callback();
        } finally {
            $this->refuses = $previous;
        }
    }
}
