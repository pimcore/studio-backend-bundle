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

use const STDERR;
use Closure;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Generator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollRelationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\GroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyGroupRelationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyTypeEngineFitResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchIndexRemapTriggerInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyContext;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyDiagnostics;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyRefusals;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryStoreInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactKeyWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactNamedEntityWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParserInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactRelationWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactStoredEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactTargetMatcher;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\Reconciler;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreMemberPurger;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use ReflectionClass;
use function array_sum;
use function bin2hex;
use function ctype_digit;
use function fclose;
use function fopen;
use function fwrite;
use function getenv;
use function implode;
use function in_array;
use function intdiv;
use function json_encode;
use function mb_strtolower;
use function memory_get_peak_usage;
use function min;
use function random_bytes;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

/**
 * The measurement behind the claim that an apply's peak does not follow the artifact: a file of N
 * entries per section is read and a whole apply is run over it - the file's own entries behind a spill
 * that generates them instead of keeping them, and a target walk that generates its rows a chunk at a
 * time - so that what is left in PHP is what the apply itself holds. Half of the entries have a row in
 * the target and are matched by it; the other half are the remainder, which is created.
 *
 * Skipped unless AC2_MEASURE=1. The peak of a process only ever rises, so each size is a process:
 *
 *   AC2_MEASURE=1 AC2_ENTRIES=25000  vendor/bin/codecept run Unit tests/Unit/.../ArtifactParseMemoryTest.php
 *   AC2_MEASURE=1 AC2_ENTRIES=100000 vendor/bin/codecept run Unit tests/Unit/.../ArtifactParseMemoryTest.php
 *
 * @internal
 */
final class ArtifactParseMemoryTest extends Unit
{
    private const int STORE_ID = 5;

    private const int CHUNK = 200;

    public function testThePeakDoesNotFollowTheNumberOfEntries(): void
    {
        if (getenv('AC2_MEASURE') !== '1') {
            $this->markTestSkipped('A measurement, not a regression test: set AC2_MEASURE=1.');
        }

        $entries = (int) getenv('AC2_ENTRIES');
        $path = $this->writeArtifact($entries);
        $spill = $this->createGeneratingSpill($entries);
        $reconciler = $this->createReconciler($entries);

        $store = new StoreConfig();
        $store->setId(self::STORE_ID);
        $store->setIdentifier('S');
        $store->setName('ETIM');

        $before = memory_get_peak_usage(true);
        $document = (new ArtifactParser($spill))->parse($path);
        $report = $reconciler->apply($document, $store, true);

        fwrite(STDERR, sprintf(
            "\nAC2 entries=%d peak before=%d after=%d bytes, decisions=%d\n",
            $entries,
            $before,
            memory_get_peak_usage(true),
            array_sum($report->getCounts())
        ));
        @unlink($path);
        $this->assertGreaterThan(0, array_sum($report->getCounts()));
    }

    private function writeArtifact(int $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'artifact');
        $handle = fopen($path, 'wb');
        fwrite($handle, '{"store":{"identifier":"S","name":"ETIM"}');

        foreach (ArtifactSection::cases() as $section) {
            if ($section === ArtifactSection::STORE) {
                continue;
            }

            fwrite($handle, ',"' . $section->value . '":[');
            $count = $this->isGenerated($section) ? $entries : 0;

            for ($i = 0; $i < $count; ++$i) {
                fwrite($handle, ($i > 0 ? ',' : '') . json_encode(self::entry($section, $i)));
            }

            fwrite($handle, ']');
        }

        fwrite($handle, '}');
        fclose($handle);

        return $path;
    }

    /**
     * @return list<ArtifactSection>
     */
    public static function sections(): array
    {
        return [ArtifactSection::GROUPS, ArtifactSection::KEYS, ArtifactSection::KEY_GROUP_RELATIONS];
    }

    private function isGenerated(ArtifactSection $section): bool
    {
        return in_array($section, ArtifactParseMemoryTest::sections(), true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(ArtifactSection $section, int $i): array
    {
        return match ($section) {
            ArtifactSection::GROUPS => ['identifier' => 'G' . $i, 'name' => 'group' . $i],
            ArtifactSection::KEYS => [
                'identifier' => 'K' . $i,
                'name' => 'key' . $i,
                'type' => 'input',
                'definition' => ['fieldtype' => 'input', 'title' => 'Key ' . $i],
                'enabled' => true,
            ],
            default => ['group' => 'G' . $i, 'key' => 'K' . $i, 'sorter' => 0],
        };
    }

    /**
     * Keeps nothing and answers from the shape of the file: the entries of a section are generated on
     * demand, the first half of them is what a target row finds and the rest is the remainder.
     */
    private function createGeneratingSpill(int $entries): ArtifactEntryStoreInterface
    {
        return new class($entries, self::entry(...)) implements ArtifactEntryStoreInterface {
            public function __construct(private int $entries, private Closure $entry)
            {
            }

            public function open(): ArtifactEntryStoreInterface
            {
                return $this;
            }

            public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool
            {
                return true;
            }

            public function flush(): bool
            {
                return true;
            }

            public function clearSection(ArtifactSection $section): void
            {
            }

            public function findByKeys(ArtifactSection $section, array $entryKeys): array
            {
                $found = [];
                foreach ($entryKeys as $entryKey) {
                    $i = $this->index($section, $entryKey);
                    if ($i !== null) {
                        $found[$entryKey] = new ArtifactStoredEntry($entryKey, null, ($this->entry)($section, $i));
                    }
                }

                return $found;
            }

            public function findByNames(ArtifactSection $section, array $names): array
            {
                $found = [];
                foreach ($names as $name) {
                    $i = $this->index($section, $name, true);
                    if ($i !== null) {
                        $found[$name] = new ArtifactStoredEntry(
                            ($this->entry)($section, $i)['identifier'],
                            null,
                            ($this->entry)($section, $i)
                        );
                    }
                }

                return $found;
            }

            public function claim(ArtifactSection $section, array $claims): void
            {
            }

            public function remember(array $values): void
            {
            }

            public function recall(array $keys): array
            {
                return [];
            }

            public function entries(ArtifactSection $section): Generator
            {
                foreach ($this->range($section, 0) as $i) {
                    yield $this->keyOf($section, $i) => ($this->entry)($section, $i);
                }
            }

            public function unclaimed(ArtifactSection $section): Generator
            {
                $from = $section === ArtifactSection::KEY_GROUP_RELATIONS ? 0 : intdiv($this->entries, 2);

                foreach ($this->range($section, $from) as $i) {
                    yield $this->keyOf($section, $i) => ($this->entry)($section, $i);
                }
            }

            public function close(): void
            {
            }

            /**
             * @return iterable<int>
             */
            private function range(ArtifactSection $section, int $from): iterable
            {
                $count = in_array($section, ArtifactParseMemoryTest::sections(), true)
                    ? $this->entries
                    : 0;

                for ($i = $from; $i < $count; ++$i) {
                    yield $i;
                }
            }

            private function keyOf(ArtifactSection $section, int $i): string
            {
                return match ($section) {
                    ArtifactSection::GROUPS => 'G' . $i,
                    ArtifactSection::KEYS => 'K' . $i,
                    default => 'G' . $i . ArtifactParserInterface::ENTRY_KEY_SEPARATOR . 'K' . $i,
                };
            }

            private function index(ArtifactSection $section, string $text, bool $byName = false): ?int
            {
                $prefix = match ($section) {
                    ArtifactSection::GROUPS => $byName ? 'group' : 'G',
                    ArtifactSection::KEYS => $byName ? 'key' : 'K',
                    default => null,
                };

                if ($prefix === null || !str_starts_with(mb_strtolower($text), mb_strtolower($prefix))) {
                    return null;
                }

                $digits = substr($text, strlen($prefix));

                return ctype_digit($digits) && (int) $digits < $this->entries ? (int) $digits : null;
            }
        };
    }

    /**
     * The repositories answer with the rows of the first half of the entries, a chunk per call and
     * generated when asked, so that the target is no more held in PHP than the file is.
     */
    private function createReconciler(int $entries): Reconciler
    {
        $rows = intdiv($entries, 2);

        $storeRepository = $this->implement(StoreRepositoryInterface::class);
        $subGroupRepository = $this->implement(SubGroupRepositoryInterface::class);
        $collectionRepository = $this->implement(CollectionRepositoryInterface::class);
        $groupRepository = $this->implement(GroupRepositoryInterface::class, [
            'getChunkAfterId' => static function (int $storeId, int $afterId, int $limit, ?bool $withIdentifier = null) use ($rows): array {
                $found = [];
                for ($id = $afterId + 1; $id <= min($rows, $afterId + $limit) && $withIdentifier !== false; ++$id) {
                    $group = new GroupConfig();
                    $group->setId($id);
                    $group->setStoreId(self::STORE_ID);
                    $group->setName('group' . ($id - 1));
                    $group->setIdentifier('G' . ($id - 1));
                    $found[] = $group;
                }

                return $found;
            },
        ]);
        $keyRepository = $this->implement(KeyRepositoryInterface::class, [
            'getChunkAfterId' => static function (int $storeId, bool $disabledOnly, int $afterId, int $limit, ?bool $withIdentifier = null) use ($rows): array {
                $found = [];
                for ($id = $afterId + 1; $id <= min($rows, $afterId + $limit) && !$disabledOnly && $withIdentifier !== false; ++$id) {
                    $key = new KeyConfig();
                    $key->setId($id);
                    $key->setStoreId(self::STORE_ID);
                    $key->setIdentifier('K' . ($id - 1));
                    $key->setName('key' . ($id - 1));
                    $key->setType('input');
                    $key->setEnabled(true);
                    $found[] = $key;
                }

                return $found;
            },
        ]);
        $keyGroupRelationRepository = $this->implement(KeyGroupRelationRepositoryInterface::class);
        $collectionRelationRepository = $this->implement(CollRelationRepositoryInterface::class);

        $parser = new ArtifactParser(new InMemoryArtifactEntryStore());
        $matcher = new ArtifactTargetMatcher(new InMemoryKeyLocalizationResolver());
        $diagnostics = new ApplyDiagnostics();
        $refusals = new ApplyRefusals(
            $collectionRepository,
            $groupRepository,
            $keyGroupRelationRepository,
            $this->createEngineThatRefusesNothing(),
            $subGroupRepository
        );
        $remapTrigger = $this->createRemapTrigger();

        return new Reconciler(
            $matcher,
            new ArtifactEntryWriter(
                $matcher,
                $diagnostics,
                new ArtifactRelationWriter(
                    $parser,
                    $matcher,
                    $diagnostics,
                    $refusals,
                    $collectionRelationRepository,
                    $keyGroupRelationRepository
                ),
                new ArtifactNamedEntityWriter(
                    $parser,
                    $matcher,
                    $diagnostics,
                    $refusals,
                    $this->createLabelWriter()
                ),
                new ArtifactKeyWriter(
                    $parser,
                    $matcher,
                    $diagnostics,
                    $refusals,
                    $this->createLabelWriter(),
                    $keyRepository,
                    $remapTrigger
                )
            ),
            $diagnostics,
            $collectionRepository,
            $this->makeEmpty(Connection::class),
            $groupRepository,
            $keyRepository,
            $remapTrigger,
            new StoreMemberPurger(
                $diagnostics,
                $collectionRepository,
                $collectionRelationRepository,
                $groupRepository,
                $keyGroupRelationRepository,
                $keyRepository,
                $remapTrigger,
                $subGroupRepository
            ),
            $storeRepository,
            $subGroupRepository
        );
    }

    /**
     * Written out rather than stubbed: a stub keeps every call it answers, with its arguments, and at
     * the size of this test that is the thing that grows.
     */
    private function createEngineThatRefusesNothing(): KeyTypeEngineFitResolverInterface
    {
        return new class() implements KeyTypeEngineFitResolverInterface {
            public function findRefusingEngine(string $type, ?string $delegateType, ?int $storeId): ?string
            {
                return null;
            }

            public function findEngineRefusingDeclaration(string $type, ?array $definition, ?int $storeId): ?array
            {
                return null;
            }

            public function findWithdrawnTypes(array $types): array
            {
                return [];
            }

            public function findDelegateThatIsNotAKeyType(?string $delegateType): ?string
            {
                return null;
            }
        };
    }

    private function createRemapTrigger(): SearchIndexRemapTriggerInterface
    {
        return new class() implements SearchIndexRemapTriggerInterface {
            public function noteFlagChange(int $storeId, ?string $definitionBefore, ?string $definitionAfter): void
            {
            }

            public function noteMappingStale(int $storeId): void
            {
            }

            public function flush(): void
            {
            }

            public function mark(): int
            {
                return 0;
            }

            public function discardSince(int $mark): void
            {
            }

            public function discard(): void
            {
            }
        };
    }

    private function createLabelWriter(): ArtifactLabelWriterInterface
    {
        return new class() implements ArtifactLabelWriterInterface {
            public function writeLabels(ApplyContext $context, ArtifactSection $section, int $entityId, array $entry): void
            {
            }
        };
    }

    /**
     * An implementation of the interface that answers what a method with that return type answers when
     * nothing happened - false, an empty list, null, nothing - and runs the handler of a method that has
     * one. Written out rather than stubbed because a stub keeps every call it answers, with the rows it
     * answered with, and at the size of this test that is the thing that grows.
     *
     * @param array<string, callable> $handlers
     */
    private function implement(string $interface, array $handlers = []): object
    {
        $methods = '';

        foreach ((new ReflectionClass($interface))->getMethods() as $method) {
            $parameters = [];
            foreach ($method->getParameters() as $parameter) {
                $parameters[] = ($parameter->hasType() ? $parameter->getType() . ' ' : '')
                    . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName()
                    . ($parameter->isDefaultValueAvailable() ? ' = ' . var_export($parameter->getDefaultValue(), true) : '');
            }

            $type = $method->getReturnType();
            $name = (string) $type;
            $default = match (true) {
                $name === 'void' => '',
                $name === 'bool' => 'return false;',
                $name === 'int' => 'return 0;',
                $name === 'array' => 'return [];',
                $type !== null && $type->allowsNull() => 'return null;',
                default => 'throw new \\LogicException(__FUNCTION__ . " is not answered");',
            };

            $methods .= sprintf(
                'public function %1$s(%2$s)%3$s { if (isset($this->handlers[__FUNCTION__])) { %4$s($this->handlers[__FUNCTION__])(...func_get_args()); } %5$s }',
                $method->getName(),
                implode(', ', $parameters),
                $type === null ? '' : ': ' . $name,
                $name === 'void' ? '' : 'return ',
                $default
            );
        }

        $class = 'MemoryTestDouble' . bin2hex(random_bytes(6));
        eval(sprintf('final class %s implements \\%s { public function __construct(private array $handlers) {} %s }', $class, $interface, $methods));

        return new $class($handlers);
    }
}
