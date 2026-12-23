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

use function array_key_exists;
use function count;

/**
 * What an apply knows about its entries, held in the spill beside them instead of in PHP: a bounded
 * cache over the spill that writes behind and reads through. Written keys wait in the cache until it is
 * released, and a key that is not in the cache is asked of the spill, so what is answered never depends
 * on what was warmed - warming only decides how many statements the answers cost.
 *
 * Without a spill the cache is all there is, which is the shape the apply had before its ledger moved.
 *
 * @internal
 */
final class ApplyLedger
{
    private const int CACHE_LIMIT = 20000;

    /**
     * @var array<string, string|null> null is a key known to be absent
     */
    private array $cache = [];

    /**
     * @var array<string, string>
     */
    private array $unwritten = [];

    public function __construct(
        private readonly ?ArtifactEntryStoreInterface $spill = null,
    ) {
    }

    public function get(string $key): ?string
    {
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        if ($this->spill === null) {
            return null;
        }

        $this->cache[$key] = $this->spill->recall([$key])[$key] ?? null;

        return $this->cache[$key];
    }

    public function put(string $key, string $value): void
    {
        $this->cache[$key] = $value;

        if ($this->spill === null) {
            return;
        }

        $this->unwritten[$key] = $value;

        if (count($this->cache) > self::CACHE_LIMIT) {
            $this->release();
        }
    }

    /**
     * Reads the keys in one go, so that the answers the next step asks for are in the cache.
     *
     * @param list<string> $keys
     */
    public function warm(array $keys): void
    {
        if ($this->spill === null) {
            return;
        }

        $missing = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $this->cache)) {
                $missing[$key] = $key;
            }
        }

        if ($missing === []) {
            return;
        }

        $found = $this->spill->recall(array_values($missing));
        foreach ($missing as $key) {
            $this->cache[$key] = $found[$key] ?? null;
        }
    }

    /**
     * Writes what is waiting and empties the cache: the end of a chunk, where what the next one asks
     * about is not what this one did.
     */
    public function release(): void
    {
        if ($this->spill === null) {
            return;
        }

        if ($this->unwritten !== []) {
            $this->spill->remember($this->unwritten);
            $this->unwritten = [];
        }

        $this->cache = [];
    }
}
