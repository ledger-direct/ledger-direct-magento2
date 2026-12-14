<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit;

use Hardcastle\LedgerDirect\Core\Xrpl\RefundSchema;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Hardcastle\LedgerDirect\Setup\Patch\Schema\CreateRefundNoticeTables;
use Hardcastle\LedgerDirect\Setup\Patch\Schema\CreateRefundTables;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Type\Db\ConnectionFactoryInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The refund tables come from a schema patch with the core's DDL, not from etc/db_schema.xml.
 * Magento's declarative schema drops a declared and whitelisted table while its module is
 * registered but not enabled (module:disable, and the first setup:upgrade after a reinstall);
 * the refund tables are a record the ledger cannot restore.
 */
class RefundDbSchemaTest extends TestCase
{
    /**
     * The table a shop has once the patch ran: column order, types, lengths, nullability, the
     * primary key, the four unique indexes and the others
     */
    private const DDL = <<<'SQL'
        CREATE TABLE IF NOT EXISTS `shop_ledger_direct_xrpl_refund` (
            `id` VARCHAR(32) NOT NULL,
            `schema_version` INT UNSIGNED NOT NULL,
            `network` VARCHAR(16) NOT NULL,
            `status` VARCHAR(32) NOT NULL,
            `purpose` VARCHAR(32) NOT NULL,
            `platform_reference` VARCHAR(64) NOT NULL,
            `source_hash` VARCHAR(64) NOT NULL,
            `serial` INT UNSIGNED NOT NULL,
            `paying_account` VARCHAR(64) NOT NULL,
            `destination` VARCHAR(64) NOT NULL,
            `destination_tag` INT UNSIGNED NULL DEFAULT NULL,
            `destination_origin` VARCHAR(16) NOT NULL,
            `destination_attestation` VARCHAR(32) NULL DEFAULT NULL,
            `asset_currency` VARCHAR(40) NOT NULL,
            `asset_issuer` VARCHAR(64) NULL DEFAULT NULL,
            `amount` VARCHAR(128) NOT NULL,
            `fiat_amount` VARCHAR(32) NULL DEFAULT NULL,
            `fiat_currency` VARCHAR(8) NULL DEFAULT NULL,
            `reference` VARCHAR(64) NOT NULL,
            `reason` LONGTEXT NULL DEFAULT NULL,
            `created_at` INT UNSIGNED NOT NULL,
            `created_by` VARCHAR(190) NULL DEFAULT NULL,
            `created_ledger` BIGINT UNSIGNED NOT NULL,
            `executed_hash` VARCHAR(64) NULL DEFAULT NULL,
            `executed_ledger` BIGINT UNSIGNED NULL DEFAULT NULL,
            `executed_at` INT UNSIGNED NULL DEFAULT NULL,
            `executed_account` VARCHAR(64) NULL DEFAULT NULL,
            `delivered_amount` VARCHAR(128) NULL DEFAULT NULL,
            `matched_by` VARCHAR(16) NULL DEFAULT NULL,
            `deviation` VARCHAR(64) NOT NULL,
            `closed_at` INT UNSIGNED NULL DEFAULT NULL,
            `booking_claimed_until` INT UNSIGNED NULL DEFAULT NULL,
            `booked_at` INT UNSIGNED NULL DEFAULT NULL,
            `booking_note` LONGTEXT NULL DEFAULT NULL,
            `findings` LONGTEXT NOT NULL,
            `open_key` VARCHAR(64) NULL DEFAULT NULL,
            `version` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_ledger_direct_xrpl_refund_source` (`network`, `source_hash`, `serial`),
            UNIQUE KEY `uniq_ledger_direct_xrpl_refund_open_key` (`open_key`),
            UNIQUE KEY `uniq_ledger_direct_xrpl_refund_executed_hash` (`executed_hash`),
            UNIQUE KEY `uniq_ledger_direct_xrpl_refund_reference` (`network`, `reference`),
            KEY `idx_ledger_direct_xrpl_refund_platform` (`platform_reference`),
            KEY `idx_ledger_direct_xrpl_refund_destination` (`network`, `paying_account`, `destination`),
            KEY `idx_ledger_direct_xrpl_refund_watched` (`network`, `status`, `closed_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        SQL;

    /**
     * The tables get the names the repository looks for: Magento's own ResourceConnection decides,
     * and it leaves a name alone that already starts with the configured prefix.
     *
     * @dataProvider tablePrefixes
     */
    #[DataProvider('tablePrefixes')]
    public function testThePatchRunsTheCoresStatementsForBothChainsUnderTheNamesMagentoUses(
        string $configured,
        string $prefix
    ): void {
        [$setup, $resourceConnection, $executed] = $this->shop($configured);

        (new CreateRefundTables($setup, $resourceConnection))->apply();

        $this->assertSame(
            array_merge(RefundSchema::mysql($prefix, chain: 'XRPL'), RefundSchema::mysql($prefix, chain: 'XAHAU')),
            $executed->getArrayCopy()
        );
    }

    /**
     * The notice tables the same way, under LD-0020's names
     *
     * @dataProvider tablePrefixes
     */
    #[DataProvider('tablePrefixes')]
    public function testTheNoticePatchCreatesBothChainsNoticeTablesUnderTheNamesMagentoUses(
        string $configured,
        string $prefix
    ): void {
        [$setup, $resourceConnection, $executed] = $this->shop($configured);
        $store = new RefundNoticeStore($resourceConnection);

        (new CreateRefundNoticeTables($setup, $resourceConnection, $store))->apply();

        $this->assertSame(
            array_merge($store->mysql($prefix, 'XRPL'), $store->mysql($prefix, 'XAHAU')),
            $executed->getArrayCopy()
        );
        $this->assertSame(<<<SQL
            CREATE TABLE IF NOT EXISTS `{$prefix}ledger_direct_xahau_refund_notice` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `kind` VARCHAR(16) NOT NULL,
                `refund_id` VARCHAR(32) NOT NULL,
                `platform_reference` VARCHAR(64) NOT NULL,
                `text` TEXT NOT NULL,
                `created_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ledger_direct_xahau_refund_notice_kind` (`kind`, `id`),
                KEY `idx_ledger_direct_xahau_refund_notice_platform` (`platform_reference`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            SQL, $executed[2]);
        $this->assertSame(<<<SQL
            CREATE TABLE IF NOT EXISTS `{$prefix}ledger_direct_xahau_refund_notice_read` (
                `notice_id` INT UNSIGNED NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `read_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`notice_id`, `user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            SQL, $executed[3]);
    }

    /**
     * A shop whose connection records the statements it runs, with this table prefix configured
     *
     * @return array{0: SchemaSetupInterface, 1: ResourceConnection, 2: \ArrayObject<int, string>}
     */
    private function shop(string $configured): array
    {
        $executed = new \ArrayObject();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('query')->willReturnCallback(function (string $sql) use ($executed) {
            $executed[] = $sql;
            return null;
        });
        $connection->method('getTableName')->willReturnArgument(0);
        $setup = $this->createStub(SchemaSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $config = $this->createStub(ResourceConnection\ConfigInterface::class);
        $config->method('getConnectionName')->willReturn('default');
        // The prefix as a shop configures it, in app/etc/env.php.
        $deploymentConfig = $this->createStub(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(
            static fn (string $path) => match ($path) {
                ConfigOptionsListConstants::CONFIG_PATH_DB_PREFIX => $configured,
                ConfigOptionsListConstants::CONFIG_PATH_DB_CONNECTIONS . '/default' => ['host' => 'localhost'],
            }
        );
        $connectionFactory = $this->createStub(ConnectionFactoryInterface::class);
        $connectionFactory->method('create')->willReturn($connection);

        return [$setup, new ResourceConnection($config, $connectionFactory, $deploymentConfig), $executed];
    }

    /**
     * The patch has run in shops and does not run again. A core whose refund table differs from
     * this one needs a patch of its own that changes the tables there.
     *
     * @dataProvider chains
     */
    #[DataProvider('chains')]
    public function testTheCoresRefundTableIsTheOneThePatchCreated(string $chain, string $name): void
    {
        $this->assertSame(
            [str_replace('ledger_direct_xrpl_refund', $name, self::DDL)],
            RefundSchema::mysql('shop_', chain: $chain)
        );
    }

    public function testTheRefundTablesAreNeitherDeclaredNorWhitelisted(): void
    {
        $xml = new SimpleXMLElement((string) file_get_contents(dirname(__DIR__, 2) . '/etc/db_schema.xml'));
        // No whitelist file is the same as an empty one (see DbSchemaTest).
        $path = dirname(__DIR__, 2) . '/etc/db_schema_whitelist.json';
        $whitelist = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        $this->assertIsArray($whitelist, 'the whitelist is a JSON object');

        $notices = array_values(RefundNoticeStore::TABLES);
        $tables = [RefundSchema::TABLE, RefundSchema::TABLE_XAHAU, ...$notices];
        foreach ($notices as $notice) {
            $tables[] = $notice . '_read';
        }
        foreach ($tables as $table) {
            $this->assertSame([], $xml->xpath('/schema/table[@name="' . $table . '"]'), "$table is not declared");
            $this->assertArrayNotHasKey($table, $whitelist, "$table is not whitelisted");
        }
    }

    public function testNothingRevertsThePatch(): void
    {
        $this->assertNotInstanceOf(
            PatchRevertableInterface::class,
            new CreateRefundTables(
                $this->createStub(SchemaSetupInterface::class),
                $this->createStub(ResourceConnection::class)
            )
        );
        $this->assertNotInstanceOf(
            PatchRevertableInterface::class,
            new CreateRefundNoticeTables(
                $this->createStub(SchemaSetupInterface::class),
                $this->createStub(ResourceConnection::class),
                $this->createStub(RefundNoticeStore::class)
            )
        );
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/Setup/Uninstall.php');
    }

    public static function tablePrefixes(): iterable
    {
        yield 'none' => ['', ''];
        yield 'shop_' => ['shop_', 'shop_'];
        yield 'led, the start of the names' => ['led', ''];
    }

    public static function chains(): iterable
    {
        yield 'XRPL' => ['XRPL', 'ledger_direct_xrpl_refund'];
        yield 'XAHAU' => ['XAHAU', 'ledger_direct_xahau_refund'];
    }
}
