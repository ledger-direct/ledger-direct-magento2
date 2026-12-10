<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Setup\Patch\Schema;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Drops the column `ctid` that releases up to 1.1.1 created in ledger_direct_xrpl_tx.
 *
 * The CTID lives in `tx_ctid` since 1.1.2 (core 0.9); etc/db_schema.xml adds that column and
 * copies the values over (migrateDataFrom). Until now the declarative schema dropped `ctid`
 * afterwards because the table was listed in db_schema_whitelist.json. The module's tables are
 * no longer listed there: Magento drops every listed table of a module that is registered but
 * disabled. A shop that upgrades straight from 1.1.1 or older would therefore keep `ctid`, a
 * NOT NULL column without a default under a name PostgreSQL reserves; inserts that leave it out
 * pass only because Magento's connection runs without a strict SQL mode.
 *
 * `ctid` is dropped only once `tx_ctid` carries its values: an empty `tx_ctid` is filled from
 * `ctid` first, and the column stays while any row still holds a different value. Without
 * either column - a fresh installation, or a shop that went through 1.1.2 - nothing happens.
 */
class DropLegacyCtidColumn implements SchemaPatchInterface
{
    private const TABLE = 'ledger_direct_xrpl_tx';

    private const LEGACY_COLUMN = 'ctid';

    private const COLUMN = 'tx_ctid';

    /**
     * @var SchemaSetupInterface
     */
    private SchemaSetupInterface $schemaSetup;

    /**
     * @param SchemaSetupInterface $schemaSetup
     */
    public function __construct(SchemaSetupInterface $schemaSetup)
    {
        $this->schemaSetup = $schemaSetup;
    }

    /**
     * @inheritdoc
     */
    public function apply(): self
    {
        $connection = $this->schemaSetup->getConnection();
        $table = $this->schemaSetup->getTable(self::TABLE);
        // The declarative schema has just changed the table in this run; ask the database again.
        $connection->resetDdlCache($table);

        if (!$connection->isTableExists($table)
            || !$connection->tableColumnExists($table, self::LEGACY_COLUMN)
            || !$connection->tableColumnExists($table, self::COLUMN)
        ) {
            return $this;
        }

        $legacy = $connection->quoteIdentifier(self::LEGACY_COLUMN);
        $current = $connection->quoteIdentifier(self::COLUMN);

        $connection->update(
            $table,
            [self::COLUMN => new Expression($legacy)],
            [$current . ' = ?' => '', $legacy . ' <> ?' => '']
        );

        // Compared byte for byte: the table's collation ignores case and trailing spaces.
        $notCarried = $connection->select()
            ->from($table, [new Expression('COUNT(*)')])
            ->where($legacy . ' <> ?', '')
            ->where('BINARY ' . $current . ' <> BINARY ' . $legacy);

        if ((int) $connection->fetchOne($notCarried) === 0) {
            $connection->dropColumn($table, self::LEGACY_COLUMN);
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
