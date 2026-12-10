<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Port;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundSchema;
use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Sql\Expression;

/**
 * Platform side of the core's {@see RefundRepositoryInterface}, on Magento's default DB
 * connection. Storage primitives only: which refund may exist, what executes it and what a
 * payment on the ledger means is decided in the core.
 *
 * One instance per chain, like MagentoXrplTransactionRepository: `ledger_direct_xrpl_refund` by
 * default, `ledger_direct_xahau_refund` for XAHAU (the core's {@see RefundSchema}); etc/di.xml
 * builds the Xahau instance as a virtual type. A row does not say which chain it is from, the
 * table does, so a refund of another chain is refused before anything is written.
 *
 * Rows are Refund::toRow() and are read with Refund::fromRow(), which reads strictly: a row that
 * is not a refund is an exception, not a guess. Four rules hold only as the table's unique
 * indexes, because two requests can arrive at the same moment: the numbering per incoming
 * payment, the open key, the execution hash, the reference. insert() and update() report a
 * refusal by one of them as false; there is no query-then-write here.
 *
 * Magento's connection runs without a strict SQL mode, so the database would cut a value that is
 * longer than its column, or not UTF-8, and store the rest. Such a value is refused here instead,
 * before anything is written. So is a character outside the Basic Multilingual Plane, an emoji
 * say: Magento 2.4.7 connects with `SET NAMES utf8`, three bytes per character at most, and so
 * does any shop whose env.php still says so; the database would store a `?` in its place. The
 * rule holds on every release, so a refund reads back as it was written whatever the connection.
 *
 * **The table is a record, not a cache.** There is deliberately no truncate() and no delete: what
 * a row holds cannot be synced back from the ledger, and with the row gone the payment it
 * refunded could be refunded in full again.
 */
class MagentoRefundRepository implements RefundRepositoryInterface
{
    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resourceConnection;

    /**
     * @var string
     */
    private string $chain;

    /**
     * @var string
     */
    private string $table;

    /**
     * The most characters each varchar column holds
     *
     * @var array<string, int>
     */
    private array $lengths = [];

    /**
     * @param ResourceConnection $resourceConnection
     * @param string $chain the chain whose refund table this repository works on
     * @param string|null $table the table, without a configured prefix; the chain's by default.
     *     Another one only for the database tests, which give every test a table of its own.
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        string $chain = ChainCatalog::XRPL,
        ?string $table = null
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->chain = $chain;
        // Refuses a chain that has no refund table.
        $definition = RefundSchema::tables($chain);
        $this->table = $table ?? (string) array_key_first($definition);

        foreach (current($definition)['columns'] as $column) {
            if ($column['type'] === 'string') {
                $this->lengths[$column['name']] = $column['length'];
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function insert(Refund $refund): bool
    {
        $row = $this->row($refund);

        try {
            $this->getConnection()->insert($this->getTableName(), $row);
        } catch (DuplicateException $exception) {
            // The primary key or one of the four unique indexes: nothing is stored.
            return false;
        }

        return true;
    }

    /**
     * @inheritdoc
     *
     * One statement that checks the version and writes: a second writer that read the same
     * version changes no row. The new row always differs from the stored one, in `version` at
     * least, so "no row changed" means the version had moved on or the refund does not exist.
     */
    public function update(Refund $refund, int $expectedVersion): bool
    {
        $row = $this->row($refund);
        unset($row['id']);

        try {
            $changed = $this->getConnection()->update(
                $this->getTableName(),
                $row,
                ['id = ?' => $refund->id, 'version = ?' => $expectedVersion]
            );
        } catch (DuplicateException $exception) {
            // A unique index refused the change, e.g. a payment that already executes another refund.
            return false;
        }

        return $changed === 1;
    }

    /**
     * @inheritdoc
     */
    public function find(string $id): ?Refund
    {
        return $this->select(['id' => $id])[0] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function findByReference(string $network, string $reference): ?Refund
    {
        return $this->select(['network' => $network, 'reference' => $reference])[0] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function findBySource(string $network, string $sourceHash): array
    {
        return $this->select(['network' => $network, 'source_hash' => $sourceHash], order: ['serial ASC']);
    }

    /**
     * @inheritdoc
     */
    public function findByPlatformReference(string $platformReference): array
    {
        return $this->select(['platform_reference' => $platformReference]);
    }

    /**
     * @inheritdoc
     */
    public function findByDestination(string $network, string $payingAccount, string $destination): array
    {
        return $this->select([
            'network' => $network,
            'paying_account' => $payingAccount,
            'destination' => $destination,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function findWatched(string $network, string $payingAccount, int $closedSince): array
    {
        return $this->select(
            ['network' => $network, 'paying_account' => $payingAccount],
            $this->watched($closedSince)
        );
    }

    /**
     * @inheritdoc
     *
     * Distinct byte for byte, like every lookup ({@see select()}): under the table's collation two
     * accounts that differ only in case would collapse into one, and the refunds of the other
     * would never be looked after.
     */
    public function watchedAccounts(string $network, int $closedSince): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->getTableName(), ['paying_account' => new Expression('BINARY paying_account')])
            ->where('network = ?', $network)
            ->where('BINARY network = ?', $network)
            ->where($this->watched($closedSince))
            ->order('paying_account ASC');

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * Still looked after: awaiting execution, or closed at or after the given time
     *
     * @param int $closedSince
     * @return string
     */
    private function watched(int $closedSince): string
    {
        $connection = $this->getConnection();

        return $connection->quoteInto('status = ?', Refund::STATUS_AWAITING_EXECUTION)
            . ' OR ' . $connection->quoteInto('closed_at >= ?', $closedSince);
    }

    /**
     * The refunds whose columns hold exactly the given values
     *
     * Oldest first unless told otherwise, with the id as the tie-break so the order is total. The
     * table compares text without regard to case, accents and trailing spaces: the first comparison
     * finds the rows through an index, the second, byte for byte, keeps only the exact value, as
     * the core's contract asks. `Order-A` is not `order-a`, and neither are two accounts.
     *
     * @param array $values column => value
     * @param string|null $condition a further, complete condition
     * @param string[] $order
     * @return Refund[]
     */
    private function select(
        array $values,
        ?string $condition = null,
        array $order = ['created_at ASC', 'id ASC']
    ): array {
        $connection = $this->getConnection();
        $select = $connection->select()->from($this->getTableName(), Refund::COLUMNS);
        foreach ($values as $column => $value) {
            $column = $connection->quoteIdentifier($column);
            $select->where($column . ' = ?', $value)->where('BINARY ' . $column . ' = ?', $value);
        }
        if ($condition !== null) {
            $select->where($condition);
        }
        $select->order($order);

        return array_map(
            fn (array $row): Refund => Refund::fromRow($row, $this->chain),
            $connection->fetchAll($select)
        );
    }

    /**
     * The row to store, after checking that it belongs here and fits
     *
     * @param Refund $refund
     * @return array<string, string|int|null>
     */
    private function row(Refund $refund): array
    {
        if ($refund->chain !== $this->chain) {
            throw new InvalidArgumentException(sprintf(
                'This repository stores %s refunds (%s); the refund is on %s.',
                $this->chain,
                $this->table,
                $refund->chain
            ));
        }

        $row = $refund->toRow();
        foreach ($row as $column => $value) {
            // UTF-8 of the Basic Multilingual Plane only; preg_match() fails on anything not UTF-8.
            if (is_string($value) && (preg_match('/^[\x{0}-\x{FFFF}]*\z/u', $value) !== 1
                || mb_strlen($value, 'UTF-8') > ($this->lengths[$column] ?? PHP_INT_MAX))
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Refund %s: the value of %s is not UTF-8, has a character outside the Basic '
                    . 'Multilingual Plane, or is longer than the column holds.',
                    $refund->id,
                    $column
                ));
            }
        }

        return $row;
    }

    /**
     * The default DB connection
     *
     * @return AdapterInterface
     */
    private function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    /**
     * The physical table name, including a configured table prefix
     *
     * @return string
     */
    private function getTableName(): string
    {
        return $this->resourceConnection->getTableName($this->table);
    }
}
