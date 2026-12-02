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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\OptionLabel;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\AuthoredOptionsResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelPruner;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\SelectOption;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use function array_keys;
use function array_map;

/**
 * An option label is addressed by the option's value, which a definition update may rewrite. Nothing
 * holds the two together - the only foreign key is on the key id - so the rows of a value the key no
 * longer declares are dropped here or they are never reached and never cleared.
 */
final class OptionLabelPrunerTest extends Unit
{
    private const int KEY_ID = 77;

    private const string STEEL = 'steel';

    private const string ALLOY = 'alloy';

    private const string LANGUAGE_DE = 'de';

    private const string LANGUAGE_EN = 'en';

    private InMemoryOptionLabelStorage $storage;

    protected function _before(): void
    {
        $this->storage = new InMemoryOptionLabelStorage();
    }

    /**
     * @throws Exception
     */
    public function testALabelOfAValueTheKeyNoLongerDeclaresIsDropped(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');
        $this->storage->seed(self::KEY_ID, self::ALLOY, self::LANGUAGE_DE, 'Legierung');

        $this->prune([self::ALLOY]);

        $this->assertSame([self::ALLOY], $this->storedValues());
    }

    /**
     * Every language of the dropped value goes, not just the one that happens to be read first.
     *
     * @throws Exception
     */
    public function testEveryLanguageOfTheDroppedValueGoes(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_EN, 'Steel');
        $this->storage->seed(self::KEY_ID, self::ALLOY, self::LANGUAGE_EN, 'Alloy');

        $this->prune([self::ALLOY]);

        $this->assertSame([self::ALLOY], $this->storedValues());
    }

    /**
     * A rename is a value that went and a value that arrived; the label of the old spelling is not
     * carried over, because nothing in the definition says the two are the same option.
     *
     * @throws Exception
     */
    public function testARenamedValueLosesItsLabelRatherThanKeepingAnUnreachableOne(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');

        $this->prune(['stainless_steel']);

        $this->assertSame([], $this->storedValues());
    }

    /**
     * @throws Exception
     */
    public function testALabelOfAValueTheKeyStillDeclaresIsKept(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');

        $this->prune([self::STEEL, self::ALLOY]);

        $this->assertSame([self::STEEL], $this->storedValues());
    }

    /**
     * A key whose options come from a provider declares no vocabulary of its own to compare
     * against, and the switch may be undone, so its rows are left where they are.
     *
     * @throws Exception
     */
    public function testAKeyThatDoesNotAuthorItsOptionsIsLeftAlone(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');

        $this->prune([self::ALLOY], authorsOwnOptions: false);

        $this->assertSame([self::STEEL], $this->storedValues());
    }

    /**
     * Nothing resolved means nothing to compare against, which is not the same as "no option
     * survived": a key answering null here must not have its labels deleted.
     *
     * @throws Exception
     */
    public function testAKeyWhoseOptionsCannotBeResolvedIsLeftAlone(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, 'Stahl');

        $this->prune(null);

        $this->assertSame([self::STEEL], $this->storedValues());
    }

    /**
     * @param string[]|null $declared
     *
     * @throws Exception
     */
    private function prune(?array $declared, bool $authorsOwnOptions = true): void
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId(self::KEY_ID);

        $authored = $this->makeEmpty(AuthoredOptionsResolverInterface::class, [
            'authorsOwnOptions' => $authorsOwnOptions,
        ]);

        $options = $declared === null
            ? null
            : array_map(static fn (string $value): SelectOption => new SelectOption($value, $value), $declared);

        $resolver = $this->makeEmpty(KeyOptionsResolverInterface::class, ['getOptions' => $options]);

        (new OptionLabelPruner($authored, $resolver, $this->storage))->pruneRemovedValues($keyConfig);
    }

    /**
     * @return string[]
     */
    private function storedValues(): array
    {
        $values = [];

        foreach ($this->storage->getByKey(self::KEY_ID) as $row) {
            /** @var OptionLabel $row */
            $values[$row->getOptionValue()] = true;
        }

        return array_keys($values);
    }
}
