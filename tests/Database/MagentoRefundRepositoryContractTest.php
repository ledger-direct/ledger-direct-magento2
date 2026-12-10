<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Database;

use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Testing\RefundRepositoryContractTestCase;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundSchema;
use Hardcastle\LedgerDirect\Port\MagentoRefundRepository;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\TableNotFoundException;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Logger\Quiet;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table as DtoFactoriesTable;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;

/**
 * The core's contract for a refund repository, against MySQL or MariaDB through Magento's own
 * adapter, the one a shop uses. Four of its cases are the only thing between two simultaneous
 * requests and a payment refunded or assigned twice, and they hold only because the table has the
 * core's unique indexes: each test gets a table of its own from RefundSchema::mysql(), the DDL
 * Setup/Patch/Schema/CreateRefundTables runs in a shop, and drops it afterwards.
 *
 * Needs a database of its own, named by LD_TEST_DB_HOST (host or host:port), LD_TEST_DB_NAME,
 * LD_TEST_DB_USER and LD_TEST_DB_PASSWORD. Without LD_TEST_DB_HOST every case is skipped; with it,
 * a database that cannot be reached is an error. The XRP Ledger's table here,
 * MagentoXahauRefundRepositoryContractTest runs every case again on Xahau's.
 */
class MagentoRefundRepositoryContractTest extends RefundRepositoryContractTestCase
{
    private static ?Mysql $connection = null;

    /** @var string[] the tables this test created */
    private array $tables = [];

    protected function setUp(): void
    {
        if ((string) getenv('LD_TEST_DB_HOST') === '') {
            $this->markTestSkipped('No test database: set LD_TEST_DB_HOST and the other LD_TEST_DB_* variables.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tables as $table) {
            // Not dropTable(): it reports to Magento's schema listener, which needs an installed shop.
            self::connection()->query('DROP TABLE IF EXISTS ' . self::connection()->quoteIdentifier($table));
        }
        $this->tables = [];
    }

    protected function repository(): RefundRepositoryInterface
    {
        return $this->repositoryOn($this->chain());
    }

    public function testAnIdIsLookedUpInLowerCaseOnly(): void
    {
        $repository = $this->repository();
        $refund = $this->refund(10);
        $this->assertTrue($repository->insert($refund));

        $this->assertEquals($refund, $repository->find($refund->id));
        $this->assertNull($repository->find(strtoupper($refund->id)), 'the table compares without regard to case');
        $this->assertNull($repository->find(' ' . $refund->id));
    }

    /**
     * The table compares text without regard to case, accents and trailing spaces; the core's
     * contract compares exactly.
     */
    public function testALookupFindsOnlyTheExactValue(): void
    {
        $repository = $this->repository();
        $refund = $this->refundBy(1, 'admin', platformReference: 'Order-A');
        $this->assertTrue($repository->insert($refund));
        $otherCase = static fn (string $value): string => strtolower($value) === $value
            ? strtoupper($value)
            : strtolower($value);

        $this->assertEquals([$refund], $repository->findByPlatformReference('Order-A'));
        $this->assertSame([], $repository->findByPlatformReference('order-a'));
        $this->assertSame([], $repository->findByPlatformReference('Order-A '));
        $this->assertSame([], $repository->findByPlatformReference('Ordér-A'));
        $this->assertEquals([$refund], $repository->findByDestination('testnet', self::MERCHANT, self::CUSTOMER));
        $this->assertSame([], $repository->findByDestination('testnet', self::MERCHANT, $otherCase(self::CUSTOMER)));
        $this->assertSame([], $repository->findByDestination('testnet', $otherCase(self::MERCHANT), self::CUSTOMER));
        $this->assertSame([], $repository->findWatched('testnet', $otherCase(self::MERCHANT), 0));
        $this->assertNull($repository->findByReference('testnet', $otherCase($refund->reference)));
        $this->assertSame([], $repository->findBySource('testnet', $otherCase($refund->sourceHash)));
        $this->assertSame([], $repository->findBySource('TESTNET', $refund->sourceHash));
    }

    /**
     * Magento's connection runs without a strict SQL mode: the database would cut such a value
     * and store the rest, a fiat amount as another number.
     */
    public function testAValueThatDoesNotFitItsColumnIsRefusedAndNothingIsStored(): void
    {
        $repository = $this->repository();
        $tooLong = $this->refundBy(1, 'admin', fiatAmount: '1' . str_repeat('0', 32));
        $notUtf8 = $this->refundBy(2, "Zo\xEB");

        foreach ([$tooLong, $notUtf8] as $refund) {
            try {
                $repository->insert($refund);
                $this->fail('A value that does not fit is refused.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertNull($repository->find($refund->id));
            }
        }

        $stored = $this->refundBy(3, 'admin');
        $this->assertTrue($repository->insert($stored));
        $noteNotUtf8 = $this->executed($stored, hash: 3)->booked(1_800_000_700, "Gutschrift \xFC");
        try {
            $repository->update($noteNotUtf8, $stored->version);
            $this->fail('A value that does not fit is refused.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertEquals($stored, $repository->find($stored->id));
        }
    }

    /**
     * Only a duplicate means "already stored": any other database error reaches the caller.
     */
    public function testAnErrorOtherThanADuplicateIsNotTakenForOne(): void
    {
        $repository = $this->repository();
        self::connection()->query('DROP TABLE ' . self::connection()->quoteIdentifier(end($this->tables)));

        $this->expectException(TableNotFoundException::class);
        $repository->insert($this->refund(1));
    }

    /**
     * Two paying accounts that differ only in case are two accounts: the scheduled task looks
     * after the refunds of each.
     */
    public function testWatchedAccountsKeepAccountsThatDifferOnlyInCase(): void
    {
        $repository = $this->repository();
        $otherCase = strtolower(self::MERCHANT) === self::MERCHANT
            ? strtoupper(self::MERCHANT)
            : strtolower(self::MERCHANT);
        $this->assertTrue($repository->insert($this->refundBy(1, 'admin')));
        $this->assertTrue($repository->insert($this->refundBy(2, 'admin', payingAccount: $otherCase)));

        $accounts = $repository->watchedAccounts('testnet', 0);

        $this->assertCount(2, $accounts);
        $this->assertContains(self::MERCHANT, $accounts);
        $this->assertContains($otherCase, $accounts);
        $this->assertSame([], $repository->watchedAccounts('TESTNET', 0));
    }

    /**
     * A refund of this chain by a named creator, optionally with a fiat amount, for another order
     * or from another paying account
     *
     * @param int $number
     * @param string $createdBy
     * @param string|null $fiatAmount
     * @param string $platformReference
     * @param string $payingAccount
     * @return Refund
     */
    private function refundBy(
        int $number,
        string $createdBy,
        ?string $fiatAmount = null,
        string $platformReference = '42',
        string $payingAccount = self::MERCHANT
    ): Refund {
        return Refund::request(
            id: str_pad(dechex($number), 32, '0', STR_PAD_LEFT),
            chain: $this->chain(),
            network: 'testnet',
            purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: $platformReference,
            sourceHash: self::hash('source', $number),
            serial: 1,
            payingAccount: $payingAccount,
            destination: new RefundDestination(self::CUSTOMER, $number, RefundDestination::ORIGIN_SENDER),
            amount: LedgerAmount::native((string) $number),
            reference: self::hash('reference', $number),
            createdAt: 1_800_000_000,
            createdLedger: 22_475_000,
            createdBy: $createdBy,
            fiatAmount: $fiatAmount,
            fiatCurrency: $fiatAmount === null ? null : 'EUR',
        );
    }

    /**
     * A repository on a fresh table of the chain, under a prefix of this test's own
     *
     * @param string $chain
     * @return MagentoRefundRepository
     */
    private function repositoryOn(string $chain): MagentoRefundRepository
    {
        $prefix = 'ld_test_' . bin2hex(random_bytes(4)) . '_';
        foreach (RefundSchema::mysql($prefix, chain: $chain) as $statement) {
            self::connection()->query($statement);
        }
        $table = $prefix . array_key_first(RefundSchema::tables($chain));
        $this->tables[] = $table;

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn(self::connection());
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new MagentoRefundRepository($resourceConnection, $chain, $table);
    }

    /**
     * Magento's MySQL adapter, built as the shop's DI builds it, without an installed shop
     *
     * @return Mysql
     */
    private static function connection(): Mysql
    {
        if (self::$connection === null) {
            $quote = new Quote();
            $renderers = [
                'distinct' => new Select\DistinctRenderer(),
                'columns' => new Select\ColumnsRenderer($quote),
                'union' => new Select\UnionRenderer(),
                'from' => new Select\FromRenderer($quote),
                'where' => new Select\WhereRenderer(),
                'group' => new Select\GroupRenderer($quote),
                'having' => new Select\HavingRenderer(),
                'order' => new Select\OrderRenderer($quote),
                'limitcount' => new Select\LimitRenderer(),
                'forupdate' => new Select\ForUpdateRenderer(),
            ];
            $sort = 0;
            foreach ($renderers as $part => $renderer) {
                $renderers[$part] = ['renderer' => $renderer, 'sort' => $sort += 100, 'part' => $part];
            }

            self::$connection = new Mysql(
                new StringUtils(),
                new DateTime(),
                new Quiet(),
                new SelectFactory(new Select\SelectRenderer($renderers)),
                [
                    'host' => (string) getenv('LD_TEST_DB_HOST'),
                    'dbname' => (string) getenv('LD_TEST_DB_NAME'),
                    'username' => (string) getenv('LD_TEST_DB_USER'),
                    'password' => (string) getenv('LD_TEST_DB_PASSWORD'),
                    'initStatements' => 'SET NAMES utf8mb4',
                ],
                new Json(),
                // Builds DDL from declarative schema objects, which these tests do not use. A
                // parameter since Magento 2.4.8; an extra argument is ignored on 2.4.7.
                (new \ReflectionClass(DtoFactoriesTable::class))->newInstanceWithoutConstructor()
            );
        }

        return self::$connection;
    }
}
