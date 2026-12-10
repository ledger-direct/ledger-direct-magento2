<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Setup\Patch\Schema;

use Hardcastle\LedgerDirect\Setup\Patch\Schema\DropLegacyCtidColumn;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The patch against a stubbed DB adapter: when it drops the column `ctid` of releases up to
 * 1.1.1, and when it leaves the table alone. The statements themselves ran against MariaDB in a
 * shop upgraded from 1.1.1 (see the pull request's test plan).
 */
class DropLegacyCtidColumnTest extends TestCase
{
    private const TABLE = 'pfx_ledger_direct_xrpl_tx';

    /** @var AdapterInterface|MockObject */
    private $connection;

    private DropLegacyCtidColumn $patch;

    /** @var string[] the columns the table has */
    private array $columns = ['id', 'tx_ctid', 'ctid'];

    private bool $tableExists = true;

    /** @var string[]|null what the adapter described before the declarative schema added tx_ctid */
    private ?array $describedColumns = ['id', 'ctid'];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('quoteIdentifier')->willReturnCallback(fn (string $name) => '`' . $name . '`');
        $this->connection->method('isTableExists')->willReturnCallback(fn (string $table) => $this->tableExists);
        // Magento's adapter describes the table to answer this, keeps the description until its DDL
        // cache is reset, and fails for a missing table.
        $this->connection->method('resetDdlCache')->willReturnCallback(function (?string $table = null) {
            if ($table === null || $table === self::TABLE) {
                $this->describedColumns = null;
            }
        });
        $this->connection->method('tableColumnExists')->willReturnCallback(function (string $table, string $column) {
            if (!$this->tableExists) {
                throw new \RuntimeException("Table $table doesn't exist");
            }

            return $table === self::TABLE && in_array($column, $this->describedColumns ?? $this->columns, true);
        });

        $schemaSetup = $this->createMock(SchemaSetupInterface::class);
        $schemaSetup->method('getConnection')->willReturn($this->connection);
        // A configured db/table_prefix must reach every statement.
        $schemaSetup->method('getTable')->willReturnCallback(fn (string $table) => 'pfx_' . $table);

        $this->patch = new DropLegacyCtidColumn($schemaSetup);
    }

    public function testFillsAnEmptyTxCtidFromCtidAndDropsCtidOnceEveryValueIsCarried(): void
    {
        $this->givenRowsNotCarried('0');
        $this->connection->expects($this->once())
            ->method('update')
            ->with(
                self::TABLE,
                $this->callback(fn (array $bind) => array_keys($bind) === ['tx_ctid']
                    && $bind['tx_ctid'] instanceof Expression && (string) $bind['tx_ctid'] === '`ctid`'),
                ['`tx_ctid` = ?' => '', '`ctid` <> ?' => '']
            );
        $this->connection->expects($this->once())->method('dropColumn')->with(self::TABLE, 'ctid');

        $this->patch->apply();
    }

    public function testKeepsCtidWhileARowHoldsAValueTxCtidDoesNotCarry(): void
    {
        $this->givenRowsNotCarried('1');
        $this->connection->expects($this->never())->method('dropColumn');

        $this->patch->apply();
    }

    /**
     * @dataProvider nothingToDo
     */
    #[DataProvider('nothingToDo')]
    public function testLeavesTheTableAloneWithoutBothColumns(bool $tableExists, array $columns): void
    {
        $this->tableExists = $tableExists;
        $this->columns = $columns;
        $this->connection->expects($this->never())->method('update');
        $this->connection->expects($this->never())->method('dropColumn');

        $this->patch->apply();
    }

    public static function nothingToDo(): iterable
    {
        yield 'a fresh installation or one that went through 1.1.2' => [true, ['id', 'tx_ctid']];
        yield 'ctid without its replacement' => [true, ['id', 'ctid']];
        yield 'no table' => [false, []];
    }

    public function testRunsOnItsOwn(): void
    {
        $this->assertSame([], DropLegacyCtidColumn::getDependencies());
        $this->assertSame([], $this->patch->getAliases());
    }

    /**
     * The count of rows whose non-empty ctid differs from tx_ctid after the fill
     *
     * @param string $count
     * @return void
     */
    private function givenRowsNotCarried(string $count): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $wheres = [];
        $select->method('where')->willReturnCallback(function (string $condition) use ($select, &$wheres) {
            $wheres[] = $condition;

            return $select;
        });
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchOne')->willReturnCallback(function () use (&$wheres, $count) {
            $this->assertSame(['`ctid` <> ?', 'BINARY `tx_ctid` <> BINARY `ctid`'], $wheres);

            return $count;
        });
    }
}
