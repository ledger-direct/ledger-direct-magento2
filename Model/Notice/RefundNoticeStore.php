<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model\Notice;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;

/**
 * The refund notices for the admin: what the system messages show (RefundNoticeMessage), one row
 * per notice, and which admin user has marked which notice read
 *
 * Two kinds, and who may see them:
 *
 * - a **finding** on a refund (LD-0054, including a payment after a refund, LD-0096), for whoever
 *   may view orders, `Magento_Sales::actions_view`;
 * - a refund created to a **destination** somebody entered (LD-0050, LD-0092), for whoever may
 *   edit orders, `Magento_Sales::actions_edit`.
 *
 * **Read is per user.** Visibility is what keeps an entered destination in check: whoever enters
 * one may edit orders, and a notice that one user marks read for everybody could be cleared by
 * the very person it is about. So each admin user marks notices read for themselves only, and a
 * notice stays for everybody else who may see it.
 *
 * Tables per chain, named as every LedgerDirect table (LD-0020): `ledger_direct_xrpl_refund_notice`
 * and `ledger_direct_xahau_refund_notice`, each with its `…_refund_notice_read`. A notice belongs
 * to a refund, and a refund to the chain of its table. Like the refund tables they are created by
 * a schema patch (CreateRefundNoticeTables), not declared, so disabling the module keeps them.
 * Nothing here deletes a notice.
 */
class RefundNoticeStore
{
    public const KIND_FINDING = 'finding';
    public const KIND_DESTINATION = 'destination';

    /**
     * The right a user needs to see, and mark read, a notice of each kind (D5: no right of our own)
     */
    public const RESOURCES = [
        self::KIND_FINDING => 'Magento_Sales::actions_view',
        self::KIND_DESTINATION => 'Magento_Sales::actions_edit',
    ];

    /**
     * The most unread notices of one kind read for one user and chain at a time: the system message
     * is read on every admin page.
     */
    public const MAX_UNREAD = 200;

    /**
     * The notice table of each chain; its read table carries `_read` after the name
     */
    public const TABLES = [
        ChainCatalog::XRPL => 'ledger_direct_xrpl_refund_notice',
        ChainCatalog::XAHAU => 'ledger_direct_xahau_refund_notice',
    ];

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resourceConnection;

    /**
     * @var array<string, string> notice table by chain, without a configured prefix
     */
    private array $tables;

    /**
     * @param ResourceConnection $resourceConnection
     * @param array $tables notice tables by chain; the chains' own by default. Others
     *     only for the database tests, which give every test tables of their own.
     */
    public function __construct(ResourceConnection $resourceConnection, array $tables = [])
    {
        $this->resourceConnection = $resourceConnection;
        $this->tables = $tables + self::TABLES;
    }

    /**
     * The MySQL DDL of a chain's two tables, under their own names (TABLES)
     *
     * @param string $prefix what the platform puts in front of each name
     * @param string $chain
     * @return string[]
     */
    public function mysql(string $prefix, string $chain): array
    {
        if (!isset(self::TABLES[$chain])) {
            throw new InvalidArgumentException(sprintf('There are no refund notices on chain "%s".', $chain));
        }
        $notice = $prefix . self::TABLES[$chain];
        $index = 'idx_' . self::TABLES[$chain];

        return [
            'CREATE TABLE IF NOT EXISTS `' . $notice . "` (\n"
            . "    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,\n"
            . "    `kind` VARCHAR(16) NOT NULL,\n"
            . "    `refund_id` VARCHAR(32) NOT NULL,\n"
            . "    `platform_reference` VARCHAR(64) NOT NULL,\n"
            . "    `text` TEXT NOT NULL,\n"
            . "    `created_at` INT UNSIGNED NOT NULL,\n"
            . "    PRIMARY KEY (`id`),\n"
            . '    KEY `' . $index . "_kind` (`kind`, `id`),\n"
            . '    KEY `' . $index . "_platform` (`platform_reference`)\n"
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;',
            'CREATE TABLE IF NOT EXISTS `' . $notice . "_read` (\n"
            . "    `notice_id` INT UNSIGNED NOT NULL,\n"
            . "    `user_id` INT UNSIGNED NOT NULL,\n"
            . "    `read_at` INT UNSIGNED NOT NULL,\n"
            . "    PRIMARY KEY (`notice_id`, `user_id`)\n"
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;',
        ];
    }

    /**
     * Stores a notice about a refund
     *
     * @param Refund $refund
     * @param string $kind KIND_FINDING or KIND_DESTINATION
     * @param string $text in English, as plain text
     * @param int $now Unix time
     * @return int the notice's id
     */
    public function add(Refund $refund, string $kind, string $text, int $now): int
    {
        if (!isset(self::RESOURCES[$kind])) {
            throw new InvalidArgumentException(sprintf('Unknown refund notice kind "%s".', $kind));
        }

        $connection = $this->connection();
        $connection->insert($this->noticeTable($refund->chain), [
            'kind' => $kind,
            'refund_id' => $refund->id,
            'platform_reference' => $refund->platformReference,
            'text' => $text,
            'created_at' => $now,
        ]);

        return (int) $connection->lastInsertId();
    }

    /**
     * The notices of these kinds a user has not marked read, newest first, at most MAX_UNREAD
     *
     * @param string $chain
     * @param int $userId
     * @param string[] $kinds
     * @return array<int, array{id: int, kind: string, text: string, created_at: int}>
     */
    public function unread(string $chain, int $userId, array $kinds): array
    {
        if ($kinds === []) {
            return [];
        }

        $connection = $this->connection();
        $notice = $this->noticeTable($chain);
        $select = $connection->select()
            ->from(['n' => $notice], ['id', 'kind', 'text', 'created_at'])
            ->joinLeft(
                ['r' => $notice . '_read'],
                $connection->quoteInto('r.notice_id = n.id AND r.user_id = ?', $userId),
                []
            )
            ->where('r.notice_id IS NULL')
            ->where('n.kind IN (?)', $kinds)
            ->order('n.id DESC')
            ->limit(self::MAX_UNREAD);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'text' => (string) $row['text'],
            'created_at' => (int) $row['created_at'],
        ], $connection->fetchAll($select));
    }

    /**
     * Marks every notice of a kind up to and including $throughId read for a user
     *
     * Up to an id, not "all": a notice that arrives after the user looked stays unread.
     *
     * @param string $chain
     * @param int $userId
     * @param string $kind
     * @param int $throughId
     * @param int $now Unix time
     * @return int the notices marked read now
     */
    public function markRead(string $chain, int $userId, string $kind, int $throughId, int $now): int
    {
        $connection = $this->connection();
        $notice = $this->noticeTable($chain);

        $select = $connection->select()
            ->from(['n' => $notice], [
                'notice_id' => 'n.id',
                'user_id' => new Expression((string) $userId),
                'read_at' => new Expression((string) $now),
            ])
            ->joinLeft(
                ['r' => $notice . '_read'],
                $connection->quoteInto('r.notice_id = n.id AND r.user_id = ?', $userId),
                []
            )
            ->where('r.notice_id IS NULL')
            ->where('n.kind = ?', $kind)
            ->where('n.id <= ?', $throughId);

        // IGNORE: a second request of the same user may have marked a notice in between.
        return $connection->query($connection->insertFromSelect(
            $select,
            $notice . '_read',
            ['notice_id', 'user_id', 'read_at'],
            AdapterInterface::INSERT_IGNORE
        ))->rowCount();
    }

    /**
     * The notice table of a chain, with the configured prefix
     *
     * @param string $chain
     * @return string
     */
    private function noticeTable(string $chain): string
    {
        if (!isset($this->tables[$chain])) {
            throw new InvalidArgumentException(sprintf('There are no refund notices on chain "%s".', $chain));
        }

        return $this->resourceConnection->getTableName($this->tables[$chain]);
    }

    /**
     * The connection the tables are on
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }
}
