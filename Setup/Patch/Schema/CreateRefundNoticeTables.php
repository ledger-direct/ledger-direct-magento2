<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Setup\Patch\Schema;

use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use UnexpectedValueException;

/**
 * The refund notice tables of each chain, `ledger_direct_{xrpl,xahau}_refund_notice` and their
 * `…_read`, from RefundNoticeStore::mysql()
 *
 * A schema patch for the reason CreateRefundTables is one: Magento's declarative schema drops a
 * declared table once its module is disabled. The notices are part of what a refund left behind,
 * so they are declared nowhere and dropped by nothing here. `CREATE TABLE IF NOT EXISTS` leaves
 * tables that are already there as they are.
 */
class CreateRefundNoticeTables implements SchemaPatchInterface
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
     * @var RefundNoticeStore
     */
    private RefundNoticeStore $notices;

    /**
     * @param SchemaSetupInterface $schemaSetup
     * @param ResourceConnection $resourceConnection
     * @param RefundNoticeStore $notices
     */
    public function __construct(
        SchemaSetupInterface $schemaSetup,
        ResourceConnection $resourceConnection,
        RefundNoticeStore $notices
    ) {
        $this->schemaSetup = $schemaSetup;
        $this->resourceConnection = $resourceConnection;
        $this->notices = $notices;
    }

    /**
     * @inheritdoc
     */
    public function apply(): self
    {
        $connection = $this->schemaSetup->getConnection();

        foreach (RefundNoticeStore::TABLES as $chain => $table) {
            $name = $this->resourceConnection->getTableName($table);
            // As CreateRefundTables: the store reaches the table through getTableName().
            if (!str_ends_with($name, $table)) {
                throw new UnexpectedValueException(sprintf(
                    'The table %s is mapped to %s; the refund notice tables are created under their own names only.',
                    $table,
                    $name
                ));
            }

            foreach ($this->notices->mysql(substr($name, 0, -strlen($table)), $chain) as $statement) {
                $connection->query($statement);
            }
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
