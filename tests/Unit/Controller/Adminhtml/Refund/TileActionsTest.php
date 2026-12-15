<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\Attach;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\Cancel;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\Look;
use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundAction;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Model\QrCode;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The forms of a refund's tile: "Look for the payment", "Withdraw" and "Name the transaction". Each
 * is a POST with the form key for the right it needs, takes the refund by its exact id, says what
 * came of it and leads back to the tab of the order the refund is filed under.
 */
class TileActionsTest extends TestCase
{
    use Refunds;

    /** @var array<string, mixed> the posted form */
    private array $post = [];

    /** @var string[] */
    private array $rights = ['Magento_Sales::actions_view', 'Magento_Sales::actions_edit'];

    /** @var string[] the rights asked for */
    private array $askedRights = [];

    /** @var array<int, array{0: string, 1: string}> */
    private array $messages = [];

    /** @var array{0: string, 1: array}|null */
    private ?array $path = null;

    /** @var string[] what was asked of the facade */
    private array $asked = [];

    /** @var Refund[] the refunds the facade finds, by id */
    private array $stored = [];

    /** @var mixed what the facade answers to look, cancel or attach, or throws */
    private $answer = null;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        // An id with letters, so that its upper case is another text
        $this->stored = [self::aRefund(10)->id => self::aRefund(10, platformReference: '77')];
        $this->post = ['refund_id' => self::aRefund(10)->id, 'order_id' => '42'];
        $this->logger = new RecordingLogger();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actions(): iterable
    {
        yield 'look' => [Look::class, 'Magento_Sales::actions_view'];
        yield 'cancel' => [Cancel::class, 'Magento_Sales::actions_edit'];
        yield 'attach' => [Attach::class, 'Magento_Sales::actions_edit'];
    }

    /**
     * A POST action without its own CSRF rule, so Magento checks the form key and the URL's key
     * before it runs; a user without the right is refused before it runs
     *
     * @dataProvider actions
     */
    #[DataProvider('actions')]
    public function testEachIsAPostForItsRightAndRefusedWithout(string $class, string $right): void
    {
        $controller = $this->controller($class);

        $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
        $this->assertInstanceOf(RefundAction::class, $controller);
        $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
        $this->assertNotInstanceOf(CsrfAwareActionInterface::class, $controller);
        $this->assertSame($right, $class::ADMIN_RESOURCE);

        $this->rights = array_values(array_diff($this->rights, [$right]));
        $this->assertFalse($this->isAllowed($controller));
        $this->rights[] = $right;
        $this->assertTrue($this->isAllowed($controller));
        $this->assertSame([$right, $right], $this->askedRights);
    }

    /**
     * The order to return to is the one the refund is filed under, never a posted one; a refund
     * that is not there, or an id not in lower case, leads to the order grid and asks nothing
     *
     * @dataProvider actions
     */
    #[DataProvider('actions')]
    public function testTheRefundIsTakenByItsExactIdAndLeadsBackToItsOrder(string $class, string $right): void
    {
        $this->post['hash'] = str_repeat('C', 64);
        $this->answer = $class === Look::class ? [self::aRefund(10, platformReference: '77'), 'synced'] : null;
        $this->answer ??= $class === Cancel::class
            ? new RefundCancellation(self::aRefund(10, platformReference: '77')->cancelled(1_800_000_100))
            : self::aRefund(10, platformReference: '77');

        $this->controller($class)->execute();
        $this->assertSame(['sales/order/view', ['order_id' => 77, 'active_tab' => ReceivedPayments::TAB]], $this->path);
        $this->assertStringEndsWith('a', self::aRefund(10)->id, $right);

        foreach ([strtoupper(self::aRefund(10)->id), [self::aRefund(10)->id], null, str_repeat('f', 32)] as $id) {
            $this->post['refund_id'] = $id;
            $this->messages = $this->asked = [];
            $this->controller($class)->execute();
            $this->assertSame(['sales/order/', []], $this->path);
            $this->assertSame([['error', 'The refund no longer exists.']], $this->messages);
            $this->assertSame([], array_diff($this->asked, ['find ' . str_repeat('f', 32)]));
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function looks(): iterable
    {
        yield 'read' => [OrderPaymentService::SYNC_DONE, 'success', 'The ledger was read. The refund: Paid back.'];
        yield 'throttled' => [OrderPaymentService::SYNC_THROTTLED, 'notice',
            'The paying account was asked moments ago. The refund as stored: Paid back. Try again in a moment.'];
        yield 'failed' => [OrderPaymentService::SYNC_FAILED, 'warning', 'The ledger could not be read to its end. '
            . 'The refund may have been paid without this showing it yet. The refund as stored: Paid back.'];
    }

    /**
     * @dataProvider looks
     */
    #[DataProvider('looks')]
    public function testALookSaysHowTheLedgerWasReadAndWhereTheRefundStands(string $sync, string $type, string $text): void
    {
        $this->answer = [self::paid(self::aRefund(10, platformReference: '77')), $sync];

        $this->controller(Look::class)->execute();

        $this->assertSame(['look ' . self::aRefund(10)->id], array_values(array_diff($this->asked, ['find ' . self::aRefund(10)->id])));
        $this->assertSame([[$type, $text]], $this->messages);
    }

    public function testALookThatFailsIsSaidAndLogged(): void
    {
        $this->answer = new RuntimeException('cache unavailable');

        $this->controller(Look::class)->execute();

        $this->assertSame('error', $this->messages[0][0]);
        $this->assertSame(77, $this->path[1]['order_id']);
        $this->assertSame('LedgerDirect: a refund could not be looked for on the ledger', $this->logger->records()[0]['message']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function withdrawals(): iterable
    {
        yield 'withdrawn' => ['cancelled', 'success', 'The refund is withdrawn.'];
        // Also a stale tile: the refund was paid before the page was sent, so the core reads nothing.
        yield 'paid meanwhile' => ['executed', 'warning', 'Not withdrawn: the refund was paid in the meantime.'];
        yield 'the ledger could not be read to its end' => ['incomplete', 'error', 'Not withdrawn: the ledger could '
            . 'not be read to its end, so nobody knows whether the refund was paid. Nothing was withdrawn. '
            . 'Try again in a moment.'];
        yield 'anything else' => ['complete', 'warning', 'The refund changed while it was being withdrawn. Try again.'];
    }

    /**
     * Not withdrawn is never said as withdrawn
     *
     * @dataProvider withdrawals
     */
    #[DataProvider('withdrawals')]
    public function testAWithdrawalSaysWhatCameOfIt(string $case, string $type, string $text): void
    {
        $refund = self::aRefund(10, platformReference: '77');
        $now = match ($case) {
            'cancelled' => $refund->cancelled(1_800_000_100),
            'executed' => self::paid($refund),
            default => $refund,
        };
        $this->stored[$refund->id] = $now;
        $this->answer = $case === 'executed'
            ? new RefundCancellation($now)
            : new RefundCancellation($now, new ReconcileResult(self::$merchant, 'testnet', $case !== 'incomplete'));

        $this->controller(Cancel::class)->execute();

        $this->assertSame([[$type, $text]], $this->messages);
        $this->assertSame(77, $this->path[1]['order_id']);
    }

    public function testAWithdrawalThatFailsClaimsNothing(): void
    {
        $this->answer = new RuntimeException('deadlock');

        $this->controller(Cancel::class)->execute();

        $this->assertSame(
            [['error', 'Withdrawing the refund failed. Open the order again to see where the refund stands.']],
            $this->messages
        );
        $this->assertCount(1, $this->logger->records());
    }

    /**
     * The hash goes to the core as typed; nothing, blanks and a list are refused first
     */
    public function testANamedTransactionIsTextAsTyped(): void
    {
        foreach ([null, '  ', [str_repeat('C', 64)]] as $hash) {
            $this->post['hash'] = $hash;
            $this->messages = [];
            $this->controller(Attach::class)->execute();
            $this->assertSame([['error', 'Enter the hash of the transaction that paid the refund.']], $this->messages);
        }
        $this->assertSame([], preg_grep('/^attach/', $this->asked));

        $this->post['hash'] = ' ' . strtolower(str_repeat('C', 64)) . ' ';
        $this->answer = self::paid(self::aRefund(10, platformReference: '77'))->booked(1_800_000_400, 'credit memo 1');
        $this->messages = [];
        $this->controller(Attach::class)->execute();

        $this->assertContains('attach ' . self::aRefund(10)->id . ' ' . $this->post['hash'], $this->asked);
        $this->assertSame(
            [['success', 'The transaction is assigned. The refund is paid back and recorded on the order.']],
            $this->messages
        );
    }

    public function testANamedTransactionThatIsNotYetBookedSaysSo(): void
    {
        $this->post['hash'] = str_repeat('C', 64);
        $this->answer = self::paid(self::aRefund(10, platformReference: '77'));

        $this->controller(Attach::class)->execute();

        $this->assertSame([
            ['success', 'The transaction is assigned. The refund is paid back.'],
            ['warning', 'Paid back, not yet recorded on the order.'],
        ], $this->messages);
    }

    /**
     * A refusal is the core's: each reason as a translated sentence, its data in it
     */
    public function testARefusedTransactionSaysTheCoresReasons(): void
    {
        $this->post['hash'] = str_repeat('C', 64);
        $this->answer = new RefundRefusedException([
            new RefundNotice(RefundNotice::TRANSACTION_MISMATCH, true, ['field' => 'tag']),
            new RefundNotice(RefundNotice::TRANSACTION_FAILED, true, ['result' => 'tecPATH_DRY']),
        ]);

        $this->controller(Attach::class)->execute();

        $this->assertSame([
            ['error', 'That transaction does not carry the refund\'s destination tag.'],
            ['error', 'The ledger refused that transaction (tecPATH_DRY).'],
        ], $this->messages);
        $this->assertSame(['sales/order/view', ['order_id' => 77, 'active_tab' => ReceivedPayments::TAB]], $this->path);
    }

    private static function paid(Refund $refund): Refund
    {
        return $refund->executed(str_repeat('C', 64), 22_475_200, 1_800_000_300, self::$merchant,
            LedgerAmount::native('1.5'), Refund::MATCHED_BY_ATTACHED, 1_800_000_300);
    }

    private function isAllowed(RefundAction $controller): bool
    {
        return (new \ReflectionMethod($controller, '_isAllowed'))->invoke($controller);
    }

    private function controller(string $class): RefundAction
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(fn (string $name) => $this->post[$name] ?? null);
        $request->method('getParam')->willReturnCallback(fn (string $name) => $this->post[$name] ?? null);
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function (string $path, array $params = []) use ($redirect) {
            $this->path = [$path, $params];

            return $redirect;
        });
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $messages = $this->createStub(ManagerInterface::class);
        foreach (['success', 'notice', 'warning', 'error'] as $type) {
            $messages->method('add' . ucfirst($type) . 'Message')->willReturnCallback(
                function ($text) use ($type, $messages) {
                    $this->messages[] = [$type, (string) $text];

                    return $messages;
                }
            );
        }
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(function (string $resource): bool {
            $this->askedRights[] = $resource;

            return in_array($resource, $this->rights, true);
        });
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getAuthorization')->willReturn($authorization);

        $facade = $this->createStub(RefundFacade::class);
        $answer = function (string $what, ...$arguments) {
            $this->asked[] = $what . ' ' . implode(' ', $arguments);

            return $this->answer instanceof \Throwable ? throw $this->answer : $this->answer;
        };
        $facade->method('find')->willReturnCallback(function (string $id): ?Refund {
            $this->asked[] = 'find ' . $id;

            return $this->stored[$id] ?? null;
        });
        $facade->method('look')->willReturnCallback(fn (Refund $refund) => $answer('look', $refund->id));
        $facade->method('cancel')->willReturnCallback(fn (Refund $refund) => $answer('cancel', $refund->id));
        $facade->method('attach')->willReturnCallback(fn (Refund $refund, string $hash) => $answer('attach', $refund->id, $hash));
        $dates = $this->createStub(TimezoneInterface::class);

        return new $class(
            $context,
            new RefundInput($this->createStub(OrderPaymentService::class), $facade),
            $facade,
            new RefundNoticeText(),
            new Presenter(new QrCode(), $dates),
            $this->logger
        );
    }
}
