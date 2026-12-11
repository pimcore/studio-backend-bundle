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

use const JSON_ERROR_SYNTAX;
use const JSON_THROW_ON_ERROR;
use Generator;
use JsonException;
use function fclose;
use function feof;
use function fopen;
use function fread;
use function is_dir;
use function json_decode;
use function strcspn;
use function strlen;
use function strspn;
use function substr;

/**
 * Reads the top level members of a JSON file without holding the file: one member at a time, and of
 * a member that is an array one element at a time. The scanner knows strings, escapes and nesting
 * depth, which is all it takes to find where a value ends; the value itself is then decoded by
 * `json_decode()` on its own bytes, so what an element decodes to is what decoding the whole file
 * would have produced.
 *
 * What it yields is `[member, event, value]`:
 *
 * - `value`: a member that is not an array, decoded;
 * - `begin`, one `element` per element decoded, then `end`: a member that is an array;
 * - `document`: the file is not an object at all, and the value is all of it, decoded.
 *
 * @internal
 */
final class ArtifactFileReader
{
    public const string BEGIN = 'begin';

    public const string DOCUMENT = 'document';

    public const string ELEMENT = 'element';

    public const string END = 'end';

    public const string VALUE = 'value';

    private const int READ_SIZE = 65536;

    /**
     * @var resource|null
     */
    private mixed $handle = null;

    private string $buffer = '';

    private int $position = 0;

    /**
     * Whether the reader can open the source: the one question both entry points ask before anything is
     * applied, so that a path the reader opens is not refused by a narrower check of their own.
     */
    public static function canOpen(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        fclose($handle);

        return !is_dir($path);
    }

    /**
     * @return Generator<int, array{0: string, 1: string, 2: mixed}>
     *
     * @throws JsonException
     */
    public function read(string $path): Generator
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new JsonException('The file could not be opened', JSON_ERROR_SYNTAX);
        }

        $this->handle = $handle;
        $this->buffer = '';
        $this->position = 0;

        try {
            yield from $this->readDocument();
        } finally {
            fclose($handle);
            $this->handle = null;
            $this->buffer = '';
        }
    }

    /**
     * @return Generator<int, array{0: string, 1: string, 2: mixed}>
     */
    private function readDocument(): Generator
    {
        if ($this->peek() !== '{') {
            yield ['', self::DOCUMENT, $this->decode($this->scanValue())];
            $this->expectEnd();

            return;
        }

        $this->position++;

        if ($this->peek() === '}') {
            $this->position++;
            $this->expectEnd();

            return;
        }

        while (true) {
            if ($this->peek() !== '"') {
                throw $this->syntaxError();
            }

            $member = $this->decode($this->scanValue());

            if ($this->peek() !== ':') {
                throw $this->syntaxError();
            }

            $this->position++;

            if ($this->peek() === '[') {
                yield from $this->readArray((string) $member);
            } else {
                yield [(string) $member, self::VALUE, $this->decode($this->scanValue())];
            }

            $next = $this->peek();
            $this->position++;

            if ($next === '}') {
                break;
            }

            if ($next !== ',') {
                throw $this->syntaxError();
            }
        }

        $this->expectEnd();
    }

    /**
     * @return Generator<int, array{0: string, 1: string, 2: mixed}>
     */
    private function readArray(string $member): Generator
    {
        $this->position++;

        yield [$member, self::BEGIN, null];

        if ($this->peek() === ']') {
            $this->position++;

            yield [$member, self::END, null];

            return;
        }

        while (true) {
            yield [$member, self::ELEMENT, $this->decode($this->scanValue())];

            $next = $this->peek();
            $this->position++;

            if ($next === ']') {
                break;
            }

            if ($next !== ',') {
                throw $this->syntaxError();
            }
        }

        yield [$member, self::END, null];
    }

    /**
     * The first byte that is not whitespace, left in place - an empty string at the end of the file.
     *
     * @phpstan-impure
     */
    private function peek(): string
    {
        while (true) {
            if ($this->position >= strlen($this->buffer) && !$this->fill()) {
                return '';
            }

            $length = strspn($this->buffer, " \t\r\n", $this->position);
            $this->position += $length;

            if ($this->position < strlen($this->buffer)) {
                return $this->buffer[$this->position];
            }
        }
    }

    private function expectEnd(): void
    {
        if ($this->peek() !== '') {
            throw $this->syntaxError();
        }
    }

    /**
     * The bytes of the value the position stands on, consumed.
     *
     * @phpstan-impure
     */
    private function scanValue(): string
    {
        // compacted here, between two values, so that the buffer does not keep what is behind it
        if ($this->position > self::READ_SIZE) {
            $this->buffer = substr($this->buffer, $this->position);
            $this->position = 0;
        }

        if ($this->peek() === '') {
            throw $this->syntaxError();
        }

        $start = $this->position;
        $first = $this->buffer[$start];
        $end = match ($first) {
            '"' => $this->endOfString($start),
            '{', '[' => $this->endOfContainer($start),
            default => $this->endOfScalar($start),
        };

        $this->position = $end;

        return substr($this->buffer, $start, $end - $start);
    }

    /**
     * Where the string that opens at `$at` ends, as the offset after its closing quote.
     */
    private function endOfString(int $at): int
    {
        $i = $at + 1;

        while (true) {
            if ($i >= strlen($this->buffer) && !$this->fill()) {
                throw $this->syntaxError();
            }

            $i += strcspn($this->buffer, '"\\', $i);

            if ($i >= strlen($this->buffer)) {
                continue;
            }

            if ($this->buffer[$i] === '"') {
                return $i + 1;
            }

            // an escape: the byte after the backslash is part of it, whatever it is
            $i += 2;
        }
    }

    /**
     * Where the object or array that opens at `$at` ends. Only the depth and the strings are
     * tracked: whether what is between them is JSON is for the decode of the slice to say.
     */
    private function endOfContainer(int $at): int
    {
        $depth = 0;
        $i = $at;

        while (true) {
            if ($i >= strlen($this->buffer) && !$this->fill()) {
                throw $this->syntaxError();
            }

            $i += strcspn($this->buffer, '"{}[]', $i);

            if ($i >= strlen($this->buffer)) {
                continue;
            }

            $byte = $this->buffer[$i];

            if ($byte === '"') {
                $i = $this->endOfString($i);

                continue;
            }

            $depth += ($byte === '{' || $byte === '[') ? 1 : -1;
            $i++;

            if ($depth === 0) {
                return $i;
            }
        }
    }

    private function endOfScalar(int $at): int
    {
        $i = $at;

        while (true) {
            if ($i >= strlen($this->buffer) && !$this->fill()) {
                return $i;
            }

            $i += strcspn($this->buffer, ",]} \t\r\n", $i);

            if ($i < strlen($this->buffer)) {
                return $i;
            }
        }
    }

    /**
     * Whether any more of the file was read. The buffer only ever grows here, so an offset into it
     * stays good while a value is being scanned.
     */
    private function fill(): bool
    {
        if ($this->handle === null || feof($this->handle)) {
            return false;
        }

        $chunk = fread($this->handle, self::READ_SIZE);

        if ($chunk === false || $chunk === '') {
            return false;
        }

        $this->buffer .= $chunk;

        return true;
    }

    private function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function syntaxError(): JsonException
    {
        return new JsonException('Syntax error', JSON_ERROR_SYNTAX);
    }
}
