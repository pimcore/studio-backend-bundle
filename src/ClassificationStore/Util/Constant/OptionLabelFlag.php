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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant;

/**
 * The one name the option-label flag travels under.
 *
 * It is the member {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizer}
 * writes on an option array for the object editor's layout path, and it is the additional attribute
 * the configuration surfaces publish the same answer as. The two paths have to spell it the same or
 * a client reads the flag on one and nothing on the other.
 *
 * @internal
 */
final class OptionLabelFlag
{
    /**
     * Whether a stored label answered for this option, rather than the authored one being shown.
     *
     * Absent is not false: a list nobody resolved labels for says nothing either way, and a client
     * that cannot tell the two apart reports every provider-backed option as untranslated.
     */
    public const string LABEL_LOCALIZED = 'labelLocalized';
}
