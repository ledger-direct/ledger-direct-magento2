<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Setup\Patch\Schema;

use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Adds `sales_order_payment.ledger_direct_refunds`, the copy of an order's executed refunds
 * (LD-0053, LD-0094 OP1: by refund id the hash, the amount delivered, currency, issuer, purpose
 * and the time of execution), as JSON.
 *
 * A schema patch, not etc/db_schema.xml: Magento's declarative schema drops what a module declared
 * and whitelisted while the module is registered but disabled, and the copy is a record. Nothing
 * reverts the patch; the column stays when the module is disabled or removed.
 */
class AddRefundCopyColumn implements SchemaPatchInterface
{
    private const TABLE = 'sales_order_payment';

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

        if (!$connection->tableColumnExists($table, OrderPaymentService::REFUND_COPY_COLUMN)) {
            $connection->addColumn($table, OrderPaymentService::REFUND_COPY_COLUMN, [
                'type' => Table::TYPE_TEXT,
                'nullable' => true,
                'comment' => 'LedgerDirect: executed refunds of the order (JSON)',
            ]);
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
