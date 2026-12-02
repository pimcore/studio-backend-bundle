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

namespace Pimcore\Bundle\StudioBackendBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepository;

/**
 * @internal
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the classification store label locale map table ('
            . LabelLocaleMapRepository::TABLE_NAME . ')';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // no FK to the store table: the import reads the map before the store row of a created
        // store exists, and a dropped store is swept by the store delete path instead
        $this->addSql('
            CREATE TABLE IF NOT EXISTS `' . LabelLocaleMapRepository::TABLE_NAME . '` (
                `storeId` INT(11) NOT NULL,
                `canonicalColumn` VARCHAR(190) NOT NULL,
                `sourceColumn` VARCHAR(255) NOT NULL,
                `language` VARCHAR(16) NOT NULL,
                PRIMARY KEY (`storeId`, `canonicalColumn`)
            ) DEFAULT CHARSET=utf8mb4
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `' . LabelLocaleMapRepository::TABLE_NAME . '`');
    }
}
