<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model\Notice;

use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The banner shows a kind of refund notice only to an admin user with the right for it, asks the
 * store only then, shows the notices as text, and its button marks read what it counted
 */
class RefundNoticeBannerTest extends TestCase
{
    private const USER = 3;

    private const VIEW = 'Magento_Sales::actions_view';

    private const EDIT = 'Magento_Sales::actions_edit';

    /** @var array<string, list<array{chain: string, id: int, text: string, created_at: int}>> by kind, newest first */
    private array $stored = ['finding' => [], 'destination' => []];

    /** @var string[] the rights the user has */
    private array $rights = [];

    private int $userType = UserContextInterface::USER_TYPE_ADMIN;

    private int $userId = self::USER;

    /** @var list<string> the kinds the store was asked for */
    private array $asked = [];

    private bool $unreadable = false;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->stored['finding'][] = ['chain' => 'XRPL', 'id' => 1, 'text' => 'A finding.', 'created_at' => 1];
        $this->stored['destination'][] = ['chain' => 'XAHAU', 'id' => 1, 'text' => 'A destination.', 'created_at' => 1];
    }

    /**
     * @return iterable<string, array{string[], string[]}>
     */
    public static function rights(): iterable
    {
        yield 'no right' => [[], []];
        yield 'may view orders' => [[self::VIEW], ['finding']];
        yield 'may edit orders' => [[self::EDIT], ['destination']];
        yield 'may do both' => [[self::VIEW, self::EDIT], ['finding', 'destination']];
    }

    /**
     * Findings with the right to view orders, entered destinations with the right to edit them;
     * the store is asked once per kind shown and not at all without a right
     *
     * @dataProvider rights
     * @param string[] $rights
     * @param string[] $kinds
     */
    #[DataProvider('rights')]
    public function testEachKindIsShownOnlyWithItsRight(array $rights, array $kinds): void
    {
        $this->rights = $rights;

        $html = $this->banner()->html();

        $this->assertSame($kinds, $this->asked);
        $this->assertSame(in_array('finding', $kinds, true), str_contains($html, 'A finding.'));
        $this->assertSame(in_array('destination', $kinds, true), str_contains($html, 'A destination.'));
        if ($kinds === []) {
            $this->assertSame('', $html);
        }
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function notAdminUsers(): iterable
    {
        yield 'integration' => [UserContextInterface::USER_TYPE_INTEGRATION, self::USER];
        yield 'customer' => [UserContextInterface::USER_TYPE_CUSTOMER, self::USER];
        yield 'guest' => [UserContextInterface::USER_TYPE_GUEST, 0];
        yield 'admin type without an id' => [UserContextInterface::USER_TYPE_ADMIN, 0];
    }

    /**
     * @dataProvider notAdminUsers
     */
    #[DataProvider('notAdminUsers')]
    public function testNobodyButAnAdminUserSeesIt(int $type, int $id): void
    {
        $this->rights = [self::VIEW, self::EDIT];
        $this->userType = $type;
        $this->userId = $id;

        $this->assertSame('', $this->banner()->html());
        $this->assertSame([], $this->asked);
    }

    public function testWithoutUnreadNoticesThereIsNoBanner(): void
    {
        $this->rights = [self::VIEW, self::EDIT];
        $this->stored = ['finding' => [], 'destination' => []];

        $this->assertSame('', $this->banner()->html());
    }

    /**
     * The whole markup for one notice: the box, the escaped text and the read form
     */
    public function testTheMarkupOfABoxAndItsForm(): void
    {
        $this->rights = [self::VIEW];
        $this->stored['finding'] = [
            ['chain' => 'XRPL', 'id' => 4, 'text' => 'Paid <b>twice</b> & "more".', 'created_at' => 1],
        ];

        $this->assertSame(
            '<div class="messages ledger-direct-refund-notices"><div class="message message-warning">'
            . 'LedgerDirect has a finding on a refund that you have not marked read:<br>'
            . 'Paid &lt;b&gt;twice&lt;/b&gt; &amp; &quot;more&quot;.'
            . '<form method="post" action="https://shop.test/admin/ledgerdirect/notice/read/key/k/">'
            . '<input type="hidden" name="form_key" value="fk">'
            . '<input type="hidden" name="kind" value="finding">'
            . '<input type="hidden" name="ids&#x5B;XRPL&#x5D;" value="4">'
            . '<button type="submit" class="action-secondary">Mark as read</button></form></div></div>',
            $this->banner()->html()
        );
    }

    /**
     * The newest five as written, escaped once, then a count; the button marks read the five it
     * shows, by id per chain, not the ones it only counts
     */
    public function testTheNewestFiveAreShownAndTheButtonMarksWhatItCounts(): void
    {
        $this->rights = [self::EDIT];
        $this->stored['destination'] = [];
        for ($n = 7; $n >= 1; $n--) {
            $this->stored['destination'][] = [
                'chain' => $n % 2 === 0 ? 'XAHAU' : 'XRPL',
                'id' => 10 + $n,
                'text' => "Notice $n by clerk<a & \"co\".",
                'created_at' => 1_800_000_000 + $n,
            ];
        }

        $html = $this->banner()->html();

        $this->assertStringContainsString(
            '<div class="message message-notice">Refunds were created to destinations entered by hand:<br>'
            . 'Notice 7 by clerk&lt;a &amp; &quot;co&quot;.<br>Notice 6 by',
            $html
        );
        $this->assertStringContainsString('Notice 3 by clerk&lt;a &amp; &quot;co&quot;.<br>And 2 more.<form', $html);
        $this->assertStringNotContainsString('Notice 2 by', $html);
        $this->assertStringContainsString('name="ids&#x5B;XRPL&#x5D;" value="17,15,13"', $html);
        $this->assertStringContainsString('name="ids&#x5B;XAHAU&#x5D;" value="16,14"', $html);
    }

    public function testPastWhatAChainReadsTheCountIsNotExact(): void
    {
        $this->rights = [self::VIEW];
        $this->stored['finding'] = [];
        for ($n = RefundNoticeStore::MAX_UNREAD; $n >= 1; $n--) {
            $this->stored['finding'][] = ['chain' => 'XRPL', 'id' => $n, 'text' => "F$n.", 'created_at' => $n];
        }

        $html = $this->banner()->html();

        $this->assertStringContainsString('F196.<br>And many more.<form', $html);
        $this->assertStringContainsString(
            'name="ids&#x5B;XRPL&#x5D;" value="200,199,198,197,196"',
            $html,
            'the button marks the five shown, not the ones counted'
        );
    }

    public function testATableThatCannotBeReadShowsNothingAndSaysSo(): void
    {
        $this->rights = [self::VIEW, self::EDIT];
        $this->unreadable = true;

        $this->assertSame('', $this->banner()->html());
        $this->assertCount(2, $this->logger->records(), 'once per kind');
    }

    private function banner(): RefundNoticeBanner
    {
        $store = $this->createStub(RefundNoticeStore::class);
        $store->method('unread')->willReturnCallback(function (int $userId, string $kind): array {
            $this->asked[] = $kind;
            $this->assertSame(self::USER, $userId);
            if ($this->unreadable) {
                throw new RuntimeException('Base table or view not found');
            }

            return $this->stored[$kind];
        });

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => in_array($resource, $this->rights, true)
        );
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($this->userType);
        $userContext->method('getUserId')->willReturn($this->userId);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn (string $route): string => 'https://shop.test/admin/' . $route . '/key/k/'
        );
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('fk');

        return new RefundNoticeBanner(
            $store,
            $authorization,
            $userContext,
            $url,
            $formKey,
            $this->escaper(),
            $this->logger
        );
    }

    /**
     * Magento's escaper, with the parts it otherwise takes from the object manager
     */
    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        $inline->method('processResponseBody')->willReturnArgument(0);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);

        return $escaper;
    }
}
