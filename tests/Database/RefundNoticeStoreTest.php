<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Database;

use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use PHPUnit\Framework\TestCase;

/**
 * The notice tables of both chains, against a database of their own: what a user has not marked
 * read, per user and kind, and marking read up to a notice
 */
class RefundNoticeStoreTest extends TestCase
{
    use TestDatabase;
    use Refunds;

    /** @var string[] */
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
            self::connection()->query('DROP TABLE IF EXISTS ' . self::connection()->quoteIdentifier($table));
        }
        $this->tables = [];
    }

    public function testEachUserMarksReadForThemselvesOnly(): void
    {
        $store = $this->store();
        $one = $store->add(self::aRefund(1), RefundNoticeStore::KIND_DESTINATION, 'One <b>', 1_800_000_001);
        $two = $store->add(self::aRefund(2), RefundNoticeStore::KIND_DESTINATION, 'Two', 1_800_000_002);
        $store->add(self::aRefund(3), RefundNoticeStore::KIND_FINDING, 'Finding', 1_800_000_003);

        $this->assertSame(
            [
                ['chain' => 'XRPL', 'id' => $two, 'text' => 'Two', 'created_at' => 1_800_000_002],
                ['chain' => 'XRPL', 'id' => $one, 'text' => 'One <b>', 'created_at' => 1_800_000_001],
            ],
            $store->unread(3, RefundNoticeStore::KIND_DESTINATION)
        );

        $this->assertSame(2, $store->markRead('XRPL', 3, RefundNoticeStore::KIND_DESTINATION, $two, 1_800_000_010));
        $this->assertSame(0, $store->markRead('XRPL', 3, RefundNoticeStore::KIND_DESTINATION, $two, 1_800_000_011));

        $this->assertSame([], $store->unread(3, RefundNoticeStore::KIND_DESTINATION));
        $this->assertCount(2, $store->unread(4, RefundNoticeStore::KIND_DESTINATION), 'another user still has them');
        $this->assertCount(1, $store->unread(3, RefundNoticeStore::KIND_FINDING), 'another kind is not marked');
    }

    public function testANoticeAfterTheOneMarkedStaysUnread(): void
    {
        $store = $this->store();
        $seen = $store->add(self::aRefund(1), RefundNoticeStore::KIND_FINDING, 'Seen', 1_800_000_001);
        $later = $store->add(self::aRefund(2), RefundNoticeStore::KIND_FINDING, 'Later', 1_800_000_002);

        $store->markRead('XRPL', 3, RefundNoticeStore::KIND_FINDING, $seen, 1_800_000_010);

        $this->assertSame([$later], array_column($store->unread(3, RefundNoticeStore::KIND_FINDING), 'id'));
    }

    /**
     * Both chains in one answer and one query, newest first; marking read stays per chain
     */
    public function testBothChainsAreReadInOneQuery(): void
    {
        $store = $this->store();
        $store->add(self::aRefund(1, 'XAHAU'), RefundNoticeStore::KIND_FINDING, 'Xahau, old', 1_800_000_001);
        $store->add(self::aRefund(2), RefundNoticeStore::KIND_FINDING, 'XRPL, between', 1_800_000_002);
        $newest = $store->add(self::aRefund(3, 'XAHAU'), RefundNoticeStore::KIND_FINDING, 'Xahau, new', 1_800_000_003);

        $profiler = self::connection()->getProfiler();
        $profiler->clear();
        $profiler->setEnabled(true);
        try {
            $unread = $store->unread(3, RefundNoticeStore::KIND_FINDING);
            $queries = $profiler->getTotalNumQueries();
        } finally {
            $profiler->setEnabled(false);
        }

        $this->assertSame(1, $queries);
        $this->assertSame(
            [['XAHAU', 'Xahau, new'], ['XRPL', 'XRPL, between'], ['XAHAU', 'Xahau, old']],
            array_map(static fn (array $notice): array => [$notice['chain'], $notice['text']], $unread)
        );

        $store->markRead('XAHAU', 3, RefundNoticeStore::KIND_FINDING, $newest, 1_800_000_010);
        $this->assertSame(['XRPL, between'], array_column($store->unread(3, RefundNoticeStore::KIND_FINDING), 'text'));
    }

    /**
     * Through a connection as Magento 2.4.7 opens it (`SET NAMES utf8`) an emoji would be stored as
     * `?`: such a notice is refused and nothing is stored
     */
    public function testACharacterOutsideTheBasicMultilingualPlaneIsRefused(): void
    {
        $store = $this->store(self::connection('SET NAMES utf8'));

        try {
            $store->add(self::aRefund(1), RefundNoticeStore::KIND_DESTINATION, "By clerk \u{1F600}", 1_800_000_001);
            $this->fail('A character outside the Basic Multilingual Plane is refused.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame([], $store->unread(3, RefundNoticeStore::KIND_DESTINATION));
        }

        $store->add(self::aRefund(2), RefundNoticeStore::KIND_DESTINATION, 'By Zoë', 1_800_000_002);
        $this->assertSame(['By Zoë'], array_column($store->unread(3, RefundNoticeStore::KIND_DESTINATION), 'text'));
    }

    private function store(?Mysql $connection = null): RefundNoticeStore
    {
        $prefix = 'ld_test_' . bin2hex(random_bytes(4)) . '_';
        $tables = [];
        $ddl = new RefundNoticeStore($this->createStub(ResourceConnection::class));
        foreach (RefundNoticeStore::TABLES as $chain => $table) {
            foreach ($ddl->mysql($prefix, $chain) as $statement) {
                self::connection()->query($statement);
            }
            $tables[$chain] = $prefix . $table;
            array_push($this->tables, $prefix . $table, $prefix . $table . '_read');
        }

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection ?? self::connection());
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new RefundNoticeStore($resourceConnection, $tables);
    }
}
