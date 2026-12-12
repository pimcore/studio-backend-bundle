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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Configuration\Store\ImportController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration\ImportReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreTransferServiceInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\SerializerInterface;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The endpoint hands the service the file that was uploaded and never its bytes: reading an upload
 * into a string is the first of the copies of the artifact the apply used to hold.
 *
 * @internal
 */
final class ImportControllerTest extends Unit
{
    private const string ARTIFACT = '{"store":{"identifier":"01STORE","name":"ETIM"}}';

    private string $path = '';

    public function testTheServiceIsHandedTheUploadedFileAndTheContentsAreNeverRead(): void
    {
        $handed = null;
        $dryRun = null;
        $service = $this->makeEmpty(StoreTransferServiceInterface::class, [
            'importStore' => function (int $storeId, string $path, bool $dry) use (&$handed, &$dryRun): ImportReport {
                $handed = $path;
                $dryRun = $dry;

                return $this->createReport();
            },
        ]);
        $file = new class($this->path) extends UploadedFile {
            public int $contentReads = 0;

            public function __construct(string $path)
            {
                parent::__construct($path, 'artifact.json', null, null, true);
            }

            public function getContent(): string
            {
                ++$this->contentReads;

                return parent::getContent();
            }
        };
        $serializer = $this->makeEmpty(SerializerInterface::class, ['serialize' => '{}']);

        (new ImportController($serializer, $service))->importStore(
            3,
            new Request(request: ['dryRun' => '1']),
            $file
        );

        $this->assertSame($file->getRealPath(), $handed);
        $this->assertTrue($dryRun);
        $this->assertSame(0, $file->contentReads);
    }

    protected function _before(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'artifact');
        file_put_contents($this->path, self::ARTIFACT);
    }

    protected function _after(): void
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
    }

    private function createReport(): ImportReport
    {
        return new ImportReport(
            created: 0,
            updated: 0,
            adopted: 0,
            matchedUnchanged: 0,
            targetOnly: 0,
            createdEntries: [],
            updatedEntries: [],
            adoptedEntries: [],
            targetOnlyEntries: [],
            conflicts: [],
            skipped: 0,
            skippedEntries: [],
            replaced: false,
            removed: 0,
            removedEntries: [],
            storedValuesRemoved: false,
        );
    }
}
