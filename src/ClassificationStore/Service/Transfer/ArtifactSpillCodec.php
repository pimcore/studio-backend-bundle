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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use const JSON_THROW_ON_ERROR;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use function array_fill;
use function hash;
use function implode;
use function json_decode;

/**
 * How an entry is addressed in, and read back out of, the temporary-table spill.
 *
 * @internal
 */
final class ArtifactSpillCodec
{
    /**
     * Hex, because it is bound through `UNHEX(?)`, so that no binary string crosses the driver.
     */
    public static function digest(ArtifactSection $section, string $value): string
    {
        return hash('sha256', $section->value . "\0" . $value);
    }

    public static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, 'UNHEX(?)'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(mixed $entry): array
    {
        return json_decode((string) $entry, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function hydrate(array $row): ArtifactStoredEntry
    {
        return new ArtifactStoredEntry(
            (string) $row['entryKey'],
            $row['claimedBy'] === null ? null : (int) $row['claimedBy'],
            self::decode($row['entry'])
        );
    }

    public static function failure(DBALException $e): DatabaseException
    {
        return new DatabaseException(
            'The configuration could not be read through the temporary table: ' . $e->getMessage(),
            $e
        );
    }
}
