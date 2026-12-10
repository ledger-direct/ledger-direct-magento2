<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model\System;

use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Hardcastle\LedgerDirect\Model\System\RefundDestinationMessage;
use Hardcastle\LedgerDirect\Model\System\RefundFindingMessage;
use Hardcastle\LedgerDirect\Model\System\RefundNoticeMessage;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A refund notice is a system message only for a user with the right for its kind, and only
 * while that user has not marked it read; its text is shown as text
 */
class RefundNoticeMessageTest extends TestCase
{
    private const USER = 3;

    /** @var array<string, array<string, list<array{id: int, kind: string, text: string, created_at: int}>>> */
    private array $stored = ['XRPL' => [], 'XAHAU' => []];

    /** @var string[] the rights the user has */
    private array $rights = [];

    private int $userType = UserContextInterface::USER_TYPE_ADMIN;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    /**
     * @return iterable<string, array{class-string<RefundNoticeMessage>, string, string, int}>
     */
    public static function kinds(): iterable
    {
        yield 'finding' => [
            RefundFindingMessage::class,
            RefundNoticeStore::KIND_FINDING,
            'Magento_Sales::actions_view',
            MessageInterface::SEVERITY_MAJOR,
        ];
        yield 'entered destination' => [
            RefundDestinationMessage::class,
            RefundNoticeStore::KIND_DESTINATION,
            'Magento_Sales::actions_edit',
            MessageInterface::SEVERITY_NOTICE,
        ];
    }

    /**
     * @dataProvider kinds
     * @param class-string<RefundNoticeMessage> $class
     */
    #[DataProvider('kinds')]
    public function testANoticeIsShownOnlyWithTheRightForItsKind(
        string $class,
        string $kind,
        string $right,
        int $severity
    ): void {
        $this->stored['XAHAU'][] = ['id' => 1, 'kind' => $kind, 'text' => 'One.', 'created_at' => 1_800_000_000];

        $this->rights = array_diff(RefundNoticeStore::RESOURCES, [$right]);
        $this->assertFalse($this->message($class)->isDisplayed(), 'the other right does not show it');

        $this->rights = [$right];
        $this->assertTrue($this->message($class)->isDisplayed());
        $this->assertSame($severity, $this->message($class)->getSeverity());

        $this->userType = UserContextInterface::USER_TYPE_INTEGRATION;
        $this->assertFalse($this->message($class)->isDisplayed(), 'nobody but an admin user sees it');
    }

    public function testWithoutUnreadNoticesThereIsNoMessage(): void
    {
        $this->rights = RefundNoticeStore::RESOURCES;

        $this->assertFalse($this->message(RefundFindingMessage::class)->isDisplayed());
    }

    /**
     * The newest five as written, escaped once, with a button that marks read up to the newest
     * notice of each chain that is shown
     */
    public function testTheTextIsEscapedAndTheButtonMarksWhatItShows(): void
    {
        $this->rights = ['Magento_Sales::actions_edit'];
        for ($id = 1; $id <= 7; $id++) {
            $chain = $id % 2 === 0 ? 'XAHAU' : 'XRPL';
            array_unshift($this->stored[$chain], [
                'id' => $id,
                'kind' => RefundNoticeStore::KIND_DESTINATION,
                'text' => "Notice $id by clerk<a & \"co\".",
                'created_at' => 1_800_000_000 + $id,
            ]);
        }

        $text = $this->message(RefundDestinationMessage::class)->getText();

        $this->assertStringStartsWith(
            'Refunds were created to destinations entered by hand:<br>Notice 7 by clerk&lt;a &amp; &quot;co&quot;.<br>'
            . 'Notice 6 by',
            $text
        );
        $this->assertStringContainsString('Notice 3 by clerk&lt;a &amp; &quot;co&quot;.<br>And 2 more.<form', $text);
        $this->assertStringNotContainsString('Notice 2 by', $text);
        $this->assertStringContainsString('action="https://shop.test/admin/ledgerdirect/notice/read/key/k/"', $text);
        foreach (['form_key' => 'fk', 'kind' => 'destination', 'through&#x5B;XRPL&#x5D;' => '7', 'through&#x5B;XAHAU&#x5D;' => '6'] as $name => $value) {
            $this->assertStringContainsString('<input type="hidden" name="' . $name . '" value="' . $value . '">', $text);
        }
    }

    /**
     * Magento shows a message again under a new identity; a new notice must come up, one marked
     * read must not keep the old one up
     */
    public function testTheIdentityChangesWithTheNoticesShown(): void
    {
        $this->rights = ['Magento_Sales::actions_view'];
        $this->stored['XRPL'][] = ['id' => 4, 'kind' => 'finding', 'text' => 'Four.', 'created_at' => 1];
        $first = $this->message(RefundFindingMessage::class)->getIdentity();

        array_unshift($this->stored['XRPL'], ['id' => 5, 'kind' => 'finding', 'text' => 'Five.', 'created_at' => 2]);
        $second = $this->message(RefundFindingMessage::class)->getIdentity();

        $this->assertStringStartsWith('ledger_direct_refund_finding_', $first);
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $this->message(RefundFindingMessage::class)->getIdentity());
    }

    public function testATableThatCannotBeReadShowsNothingAndSaysSoOnce(): void
    {
        $this->rights = RefundNoticeStore::RESOURCES;
        $this->stored = [];
        $message = $this->message(RefundFindingMessage::class);

        $this->assertFalse($message->isDisplayed());
        $message->getIdentity();
        $this->assertCount(1, $this->logger->records());
    }

    /**
     * @param class-string<RefundNoticeMessage> $class
     */
    private function message(string $class): RefundNoticeMessage
    {
        $store = $this->createStub(RefundNoticeStore::class);
        $store->method('unread')->willReturnCallback(function (string $chain, int $userId, array $kinds): array {
            if (!isset($this->stored[$chain])) {
                throw new RuntimeException('Base table or view not found');
            }
            $this->assertSame(self::USER, $userId);

            return array_values(array_filter(
                $this->stored[$chain],
                static fn (array $notice): bool => in_array($notice['kind'], $kinds, true)
            ));
        });

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => in_array($resource, $this->rights, true)
        );
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($this->userType);
        $userContext->method('getUserId')->willReturn(self::USER);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn (string $route): string => 'https://shop.test/admin/' . $route . '/key/k/'
        );
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('fk');

        return new $class($store, $authorization, $userContext, $url, $formKey, $this->escaper(), $this->logger);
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
