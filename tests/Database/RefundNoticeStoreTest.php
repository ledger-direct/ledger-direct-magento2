<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Database;

use Hardcastle\LedgerDirect\Controller\Adminhtml\Notice\Read;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Escaper;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The notice tables of both chains, against a database of their own: what a user has not marked
 * read, per user and kind, and marking read exactly the notices the banner showed, from the
 * banner through its button (Controller\Adminhtml\Notice\Read) to the tables
 */
class RefundNoticeStoreTest extends TestCase
{
    use TestDatabase;
    use Refunds;

    /** @var string[] */
    private array $tables = [];

    /** @var array<string, string> the notice tables of the last store() made, per chain */
    private array $noticeTables = [];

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

        $this->assertSame(2, $store->markRead('XRPL', 3, RefundNoticeStore::KIND_DESTINATION, [$two, $one], 1_800_000_010));
        $this->assertSame(0, $store->markRead('XRPL', 3, RefundNoticeStore::KIND_DESTINATION, [$two, $one], 1_800_000_011));

        $this->assertSame([], $store->unread(3, RefundNoticeStore::KIND_DESTINATION));
        $this->assertCount(2, $store->unread(4, RefundNoticeStore::KIND_DESTINATION), 'another user still has them');
        $this->assertCount(1, $store->unread(3, RefundNoticeStore::KIND_FINDING), 'another kind is not marked');
    }

    public function testANoticeAfterTheOneMarkedStaysUnread(): void
    {
        $store = $this->store();
        $seen = $store->add(self::aRefund(1), RefundNoticeStore::KIND_FINDING, 'Seen', 1_800_000_001);
        $later = $store->add(self::aRefund(2), RefundNoticeStore::KIND_FINDING, 'Later', 1_800_000_002);

        $store->markRead('XRPL', 3, RefundNoticeStore::KIND_FINDING, [$seen], 1_800_000_010);

        $this->assertSame([$later], array_column($store->unread(3, RefundNoticeStore::KIND_FINDING), 'id'));
    }

    /**
     * The button marks the five shown; the sixth, only counted, stays unread and is shown next
     */
    public function testWhatIsShownIsMarkedReadAndTheNextOneMovesUp(): void
    {
        $store = $this->store();
        for ($n = 1; $n <= 6; $n++) {
            $store->add(self::aRefund($n, $n % 2 === 0 ? 'XAHAU' : 'XRPL'), RefundNoticeStore::KIND_FINDING, "F$n.", 1_800_000_000 + $n);
        }

        $html = $this->bannerHtml($store, 3);
        $this->assertStringContainsString('F6.<br>F5.<br>F4.<br>F3.<br>F2.<br>And 1 more.<form', $html);

        $this->press($html, RefundNoticeStore::KIND_FINDING, $store, 3);

        $this->assertSame(['F1.'], array_column($store->unread(3, RefundNoticeStore::KIND_FINDING), 'text'));
        $this->assertStringContainsString(
            'LedgerDirect has a finding on a refund that you have not marked read:<br>F1.<form',
            $this->bannerHtml($store, 3)
        );
        $this->assertCount(6, $store->unread(4, RefundNoticeStore::KIND_FINDING), 'another user still has them');
    }

    /**
     * An id is taken at the insert, not at the commit: a notice written in a transaction that
     * commits after the banner was drawn has a lower id than one it shows, and stays unread when
     * the user presses its button
     */
    public function testANoticeWithALowerIdThatCommitsAfterTheBannerWasDrawnStaysUnread(): void
    {
        $store = $this->store();
        // A session of its own: the connection is kept per init statement.
        $writer = self::connection('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        $lateStore = $this->store($writer, $this->noticeTables);

        $writer->beginTransaction();
        try {
            $late = $lateStore->add(self::aRefund(1), RefundNoticeStore::KIND_FINDING, 'Late.', 1_800_000_001);
            $shown = $store->add(self::aRefund(2), RefundNoticeStore::KIND_FINDING, 'Shown.', 1_800_000_002);
            $html = $this->bannerHtml($store, 3);
        } finally {
            $writer->commit();
        }

        $this->assertLessThan($shown, $late);
        $this->assertStringNotContainsString('Late.', $html, 'the banner did not see it');

        $this->press($html, RefundNoticeStore::KIND_FINDING, $store, 3);

        $this->assertSame([$late], array_column($store->unread(3, RefundNoticeStore::KIND_FINDING), 'id'));
    }

    /**
     * Past what a chain reads (MAX_UNREAD) the button still marks the five shown, no more
     */
    public function testPastWhatAChainReadsOnlyTheFiveShownAreMarked(): void
    {
        $store = $this->store();
        $rows = [];
        for ($n = 1; $n <= RefundNoticeStore::MAX_UNREAD + 1; $n++) {
            $rows[] = [
                'kind' => RefundNoticeStore::KIND_FINDING,
                'refund_id' => str_pad(dechex($n), 32, '0', STR_PAD_LEFT),
                'platform_reference' => '42',
                'text' => "F$n.",
                'created_at' => 1_800_000_000 + $n,
            ];
        }
        self::connection()->insertMultiple($this->noticeTables['XRPL'], $rows);

        $html = $this->bannerHtml($store, 3);
        $this->assertStringContainsString('F201.<br>F200.<br>F199.<br>F198.<br>F197.<br>And many more.<form', $html);

        $this->press($html, RefundNoticeStore::KIND_FINDING, $store, 3);

        $read = self::connection()->fetchCol(
            'SELECT notice_id FROM ' . $this->noticeTables['XRPL'] . '_read WHERE user_id = 3 ORDER BY notice_id DESC'
        );
        $this->assertSame(['201', '200', '199', '198', '197'], array_map('strval', $read));
        $this->assertStringContainsString(
            'F196.<br>F195.<br>F194.<br>F193.<br>F192.<br>And 191 more.<form',
            $this->bannerHtml($store, 3)
        );
    }

    /**
     * Through the button, ids of another kind, chain or user mark nothing: the form is trusted no
     * further than the user's own unread notices of the kind and chain it names
     */
    public function testAForgedButtonMarksNothingButTheUsersOwnNoticesOfItsKindAndChain(): void
    {
        $store = $this->store();
        $finding = $store->add(self::aRefund(1), RefundNoticeStore::KIND_FINDING, 'Finding.', 1_800_000_001);
        $destination = $store->add(self::aRefund(2), RefundNoticeStore::KIND_DESTINATION, 'Entered.', 1_800_000_002);
        $xahau = $store->add(self::aRefund(3, 'XAHAU'), RefundNoticeStore::KIND_FINDING, 'Xahau.', 1_800_000_003);
        $store->add(self::aRefund(4, 'XAHAU'), RefundNoticeStore::KIND_FINDING, 'Xahau 2.', 1_800_000_004);
        $xahau2 = $xahau + 1;

        // A destination's id as a finding; the second Xahau id, which is no XRPL notice, under XRPL.
        $this->controller(['kind' => 'finding', 'ids' => ['XRPL' => "$destination,$xahau2"]], $store, 3)->execute();
        // A finding's id as a destination.
        $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => (string) $finding]], $store, 3)->execute();

        $this->assertCount(3, $store->unread(3, RefundNoticeStore::KIND_FINDING));
        $this->assertSame([$destination], array_column($store->unread(3, RefundNoticeStore::KIND_DESTINATION), 'id'));

        $this->controller(['kind' => 'finding', 'ids' => ['XRPL' => (string) $finding]], $store, 3)->execute();
        $this->assertCount(3, $store->unread(4, RefundNoticeStore::KIND_FINDING), 'nobody marks for another user');
        $this->assertCount(2, $store->unread(3, RefundNoticeStore::KIND_FINDING));
    }

    /**
     * Ids that are not an unread notice of this chain and kind are passed over: another kind's,
     * another chain's, one that does not exist, one read already
     */
    public function testOnlyTheUsersUnreadNoticesOfTheChainAndKindAreMarked(): void
    {
        $store = $this->store();
        $finding = $store->add(self::aRefund(1), RefundNoticeStore::KIND_FINDING, 'Finding', 1_800_000_001);
        $destination = $store->add(self::aRefund(2), RefundNoticeStore::KIND_DESTINATION, 'Entered', 1_800_000_002);
        $read = $store->add(self::aRefund(3), RefundNoticeStore::KIND_FINDING, 'Read', 1_800_000_003);
        for ($n = 4; $n <= 7; $n++) {
            $xahau = $store->add(self::aRefund($n, 'XAHAU'), RefundNoticeStore::KIND_FINDING, "Xahau $n", 1_800_000_000 + $n);
        }
        $store->markRead('XRPL', 3, RefundNoticeStore::KIND_FINDING, [$read], 1_800_000_008);
        $this->assertNotContains($xahau, [$finding, $destination, $read], 'the Xahau id is no XRPL notice');

        $marked = $store->markRead(
            'XRPL',
            3,
            RefundNoticeStore::KIND_FINDING,
            [$destination, $xahau, $read, 999_999, 0, -1],
            1_800_000_010
        );

        $this->assertSame(0, $marked);
        $unread = $store->unread(3, RefundNoticeStore::KIND_FINDING);
        $this->assertSame(
            [$finding],
            array_column(array_filter($unread, static fn (array $notice): bool => $notice['chain'] === 'XRPL'), 'id')
        );
        $this->assertCount(5, $unread, 'the four on Xahau as well');
        $this->assertSame([$destination], array_column($store->unread(3, RefundNoticeStore::KIND_DESTINATION), 'id'));
        $this->assertSame(0, $store->markRead('XRPL', 3, RefundNoticeStore::KIND_FINDING, [], 1_800_000_011));
    }

    public function testNoMoreThanAChainReadsAreMarkedAtOnce(): void
    {
        $store = $this->store();

        $this->expectException(\InvalidArgumentException::class);
        $store->markRead(
            'XRPL',
            3,
            RefundNoticeStore::KIND_FINDING,
            range(1, RefundNoticeStore::MAX_UNREAD + 1),
            1_800_000_010
        );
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

        $xahau = array_column(array_filter($unread, static fn (array $notice): bool => $notice['chain'] === 'XAHAU'), 'id');
        $this->assertContains($newest, $xahau);
        $store->markRead('XAHAU', 3, RefundNoticeStore::KIND_FINDING, $xahau, 1_800_000_010);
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

    /**
     * The banner a user with both rights sees, drawn from the store
     *
     * @param RefundNoticeStore $store
     * @param int $userId
     * @return string HTML
     */
    private function bannerHtml(RefundNoticeStore $store, int $userId): string
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_ADMIN);
        $userContext->method('getUserId')->willReturn($userId);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://shop.test/admin/ledgerdirect/notice/read/');
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('fk');
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        $inline->method('processResponseBody')->willReturnArgument(0);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);

        return (new RefundNoticeBanner($store, $authorization, $userContext, $url, $formKey, $escaper, new NullLogger()))
            ->html();
    }

    /**
     * Presses the button of a kind's box: posts its fields to the controller as that user
     *
     * @param string $html the banner
     * @param string $kind
     * @param RefundNoticeStore $store
     * @param int $userId
     * @return void
     */
    private function press(string $html, string $kind, RefundNoticeStore $store, int $userId): void
    {
        $this->assertSame(1, preg_match('#name="kind" value="' . $kind . '">(.*?)</form>#', $html, $form));
        preg_match_all('#name="ids&\#x5B;([A-Z]+)&\#x5D;" value="([0-9,]+)"#', $form[1], $fields, PREG_SET_ORDER);
        $this->assertNotSame([], $fields, 'the button names what it marks');
        $ids = [];
        foreach ($fields as [, $chain, $list]) {
            $ids[$chain] = $list;
        }

        $this->controller(['kind' => $kind, 'ids' => $ids], $store, $userId)->execute();
    }

    /**
     * The controller behind the button, for a user with both rights
     *
     * @param array<string, mixed> $params
     * @param RefundNoticeStore $store
     * @param int $userId
     * @return Read
     */
    private function controller(array $params, RefundNoticeStore $store, int $userId): Read
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $name) => $params[$name] ?? null);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($userId);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->createStub(Redirect::class));
        $messages = $this->createStub(ManagerInterface::class);
        $messages->method('addErrorMessage')->willReturnCallback(function ($message): void {
            $this->fail('Marking read failed: ' . $message);
        });

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getAuth')->willReturn($auth);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);

        return new Read($context, $store, new NullLogger());
    }

    /**
     * A store on tables of its own, or on those given
     *
     * @param Mysql|null $connection
     * @param array<string, string>|null $tables
     * @return RefundNoticeStore
     */
    private function store(?Mysql $connection = null, ?array $tables = null): RefundNoticeStore
    {
        if ($tables === null) {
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
            $this->noticeTables = $tables;
        }

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection ?? self::connection());
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new RefundNoticeStore($resourceConnection, $tables);
    }
}
