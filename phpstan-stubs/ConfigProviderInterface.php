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

namespace Pimcore\Config\SettingsStoreCopy;

/**
 * Declaration of the pimcore/pimcore interface for analysing the bundle against a pimcore/pimcore
 * that does not have it yet (see phpstan-bootstrap.php). Not loaded otherwise.
 */
interface ConfigProviderInterface
{
    public function getName(): string;

    public function getSettingsStoreScope(): string;

    public function getSettingsStoreId(): string;

    public function getConfigLocationPath(): string;

    public function getValues(): array;
}
