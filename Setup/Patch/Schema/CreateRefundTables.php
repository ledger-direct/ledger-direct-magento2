<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Setup\Patch\Schema;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundSchema;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use UnexpectedValueException;

/**
 * The refund tables, `ledger_direct_xrpl_refund` and `ledger_direct_xahau_refund`, created with
 * the core's DDL ({@see RefundSchema::mysql()}): its columns and the four unique indexes that keep
 * two simultaneous requests from refunding or assigning a payment twice.
 *
 * A schema patch, not etc/db_schema.xml, on purpose. Magento's declarative schema drops a declared
 * and whitelisted table once its module is registered but not enabled: after module:disable, and
 * on the first setup:upgrade after a reinstall. The refund tables are a record that the ledger
 * cannot restore, so they are declared nowhere and listed in no whitelist, and nothing in this
 * module drops or empties them: the patch is not revertable, uninstall with --remove-data
 * included. `CREATE TABLE IF NOT EXISTS` leaves tables that are already there as they are.
 */
class CreateRefundTables implements SchemaPatchInterface
{
    /**
     * @var SchemaSetupInterface
     */
    private SchemaSetupInterface $schemaSetup;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resourceConnection;

    /**
     * @param SchemaSetupInterface $schemaSetup
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(SchemaSetupInterface $schemaSetup, ResourceConnection $resourceConnection)
    {
        $this->schemaSetup = $schemaSetup;
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * @inheritdoc
     */
    public function apply(): self
    {
        $connection = $this->schemaSetup->getConnection();

        foreach ([ChainCatalog::XRPL, ChainCatalog::XAHAU] as $chain) {
            foreach (RefundSchema::mysql($this->prefixOf($chain), chain: $chain) as $statement) {
                $connection->query($statement);
            }
        }

        return $this;
    }

    /**
     * What Magento puts in front of the name of a chain's refund table
     *
     * The repository reaches the table through ResourceConnection::getTableName(), which adds the
     * configured table prefix only to a name that does not start with it already: with the prefix
     * "led" the table stays `ledger_direct_xrpl_refund`. The patch creates it under that name.
     *
     * @param string $chain
     * @return string
     */
    private function prefixOf(string $chain): string
    {
        $table = (string) array_key_first(RefundSchema::tables($chain));
        $name = $this->resourceConnection->getTableName($table);
        if (!str_ends_with($name, $table)) {
            throw new UnexpectedValueException(sprintf(
                'The table %s is mapped to %s; the refund tables are created under their own names only.',
                $table,
                $name
            ));
        }

        return substr($name, 0, -strlen($table));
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
