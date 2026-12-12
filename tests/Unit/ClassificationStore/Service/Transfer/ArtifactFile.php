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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactDocument;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function file_put_contents;
use function is_file;
use function iterator_to_array;
use function register_shutdown_function;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The artifact as a file, which is the only way in the code under test takes one: a JSON string a test
 * builds is written to a temporary file that is removed when the process ends.
 *
 * @internal
 */
final class ArtifactFile
{
    public static function write(string $json): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'artifact');
        file_put_contents($path, $json);

        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        return $path;
    }

    public static function parser(): ArtifactParser
    {
        return new ArtifactParser(new InMemoryArtifactEntryStore());
    }

    public static function parse(string $json, ?ArtifactParser $parser = null): ArtifactDocument
    {
        return ($parser ?? self::parser())->parse(self::write($json));
    }

    /**
     * What a section holds, in the file's order, by entry key.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function entries(ArtifactDocument $document, ArtifactSection $section): array
    {
        return iterator_to_array($document->getEntryStore()->entries($section));
    }
}
