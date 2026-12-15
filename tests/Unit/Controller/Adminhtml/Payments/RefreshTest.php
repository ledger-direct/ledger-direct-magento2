<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Controller\Adminhtml\Payments;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Payments\Refresh;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use InvalidArgumentException;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * "Refresh" syncs the order's receiving account, throttled, looks at each of the order's open
 * refunds, and leads back to the tab with a message per answer (POST, form key, the right to view
 * orders; LD-0054, LD-0092)
 */
class RefreshTest extends TestCase
{
    use Refunds;

    /** @var PaymentIntent|InvalidArgumentException|null */
    private $intent;

    /** @var string|RuntimeException what the facade's refresh() answers */
    private $sync = OrderPaymentService::SYNC_DONE;

    /** @var PaymentIntent[] */
    private array $refreshed = [];

    /** @var array<int, array{0: string, 1: string}> type and text */
    private array $messages = [];

    /** @var array{0: string, 1: array}|null */
    private ?array $path = null;

    /** @var Refund[] the order's refunds, as the local tables have them */
    private array $refunds = [];

    /** @var array<string, array{0: Refund, 1: string}|RuntimeException> what a look at a refund answers */
    private array $looks = [];

    /** @var string[] the refunds looked at, in order */
    private array $looked = [];

    /** @var RuntimeException|null what payments() throws, if anything */
    private ?RuntimeException $unreadable = null;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->intent = PaymentIntent::fromArray([
            'schema_version' => 1, 'type' => 'xrp-payment', 'chain' => 'XRPL', 'network' => 'testnet',
            'base_asset' => 'XRP', 'quote_currency' => 'EUR', 'pairing' => 'XRP/EUR', 'exchange_rate' => 8.3,
            'amount_requested' => 1.5, 'destination_account' => 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            'destination_tag' => 31337,
        ]);
        $this->logger = new RecordingLogger();
    }

    /**
     * A POST action without its own CSRF rule, so Magento checks the form key and the URL's key
     * before it runs; whoever may view orders may send it
     */
    public function testItIsAPostOnlyActionForWhoeverMayViewOrders(): void
    {
        $controller = $this->controller('42');

        $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
        $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
        $this->assertNotInstanceOf(CsrfAwareActionInterface::class, $controller);
        $this->assertSame('Magento_Sales::actions_view', Refresh::ADMIN_RESOURCE);
        $this->assertSame(ReceivedPayments::RESOURCE, Refresh::ADMIN_RESOURCE);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function answers(): array
    {
        return [
            'synced' => [OrderPaymentService::SYNC_DONE, 'success', 'The receiving account was read from the ledger.'],
            // The throttle's mark is set before the node is asked, also for a read that then failed:
            // the notice claims no read
            'throttled' => [
                OrderPaymentService::SYNC_THROTTLED,
                'notice',
                'The receiving account was asked moments ago. Try again in a moment.',
            ],
            'failed' => [
                OrderPaymentService::SYNC_FAILED,
                'warning',
                'The ledger could not be reached. The list may not be up to date.',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function syncs(): array
    {
        return array_map(static fn (array $answer): array => [$answer[0]], self::answers());
    }

    /**
     * @dataProvider answers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testEachAnswerIsSaidAndTheTabOpensAgain(string $sync, string $type, string $text): void
    {
        $this->sync = $sync;

        $this->assertInstanceOf(Redirect::class, $this->controller('42')->execute());

        $this->assertSame([$this->intent], $this->refreshed);
        $this->assertSame([[$type, $text]], $this->messages);
        $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);
    }

    public function testASyncThatThrowsIsSaidAsFailed(): void
    {
        $this->sync = new RuntimeException('cache unavailable');

        $this->controller('42')->execute();

        $this->assertSame(
            [['warning', 'The ledger could not be reached. The list may not be up to date.']],
            $this->messages
        );
    }

    /**
     * Each refund that awaits its payment is looked at, whatever the sync answered, so one the
     * merchant has paid stops offering its request; withdrawn and paid ones are not
     *
     * @dataProvider syncs
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('syncs')]
    public function testEachOpenRefundIsLookedAtAndWhatWasFoundPaidIsSaid(string $sync): void
    {
        $this->sync = $sync;
        $open = self::aRefund(1);
        $this->refunds = [$open, self::aRefund(2), self::aRefund(3)->cancelled(1_800_000_100), self::paid(self::aRefund(4))];
        $this->looks = [
            $open->id => [self::paid($open), OrderPaymentService::SYNC_DONE],
            self::aRefund(2)->id => [self::aRefund(2), OrderPaymentService::SYNC_THROTTLED],
        ];

        $this->controller('42')->execute();

        $this->assertSame([self::aRefund(1)->id, self::aRefund(2)->id], $this->looked);
        $this->assertSame([
            'success',
            'Refunds of this order found paid on the ledger: 1. They no longer offer a payment request.',
        ], $this->messages[1]);
        $this->assertCount(2, $this->messages);
    }

    /**
     * A look that throws stops neither the other looks nor the sync; it is logged and said
     */
    public function testALookThatFailsStopsNeitherTheOthersNorTheSync(): void
    {
        $this->refunds = [self::aRefund(1), self::aRefund(2)];
        $this->looks = [
            self::aRefund(1)->id => new RuntimeException('cache unavailable'),
            self::aRefund(2)->id => [self::aRefund(2), OrderPaymentService::SYNC_DONE],
        ];

        $this->controller('42')->execute();

        $this->assertSame([self::aRefund(1)->id, self::aRefund(2)->id], $this->looked);
        $this->assertSame([$this->intent], $this->refreshed);
        $this->assertSame([
            ['success', 'The receiving account was read from the ledger.'],
            [
                'warning',
                'The open refunds could not all be looked for on the ledger. '
                . 'A refund paid already may still offer its payment request.',
            ],
        ], $this->messages);
        $logged = array_column($this->logger->records(), 'context', 'message');
        $this->assertSame(
            self::aRefund(1)->id,
            $logged['LedgerDirect: an open refund could not be looked for on the ledger']['refund'] ?? null
        );
    }

    /**
     * Refunds that cannot be read leave the sync and its message as they are; the tab names them
     */
    public function testRefundsThatCannotBeReadLeaveTheSyncAlone(): void
    {
        $this->refunds = [self::aRefund(1)];
        $this->unreadable = new RuntimeException('Base table or view not found');

        $this->controller('42')->execute();

        $this->assertSame([$this->intent], $this->refreshed);
        $this->assertSame([], $this->looked);
        $this->assertSame([['success', 'The receiving account was read from the ledger.']], $this->messages);
        $this->assertContains(
            'LedgerDirect: the refunds of an order could not be read for a look',
            array_column($this->logger->records(), 'message')
        );
    }

    /**
     * A look that could not read the ledger to its end is said like one that threw
     */
    public function testALookThatCouldNotReadTheLedgerIsSaid(): void
    {
        $this->refunds = [self::aRefund(1)];
        $this->looks = [self::aRefund(1)->id => [self::aRefund(1), OrderPaymentService::SYNC_FAILED]];

        $this->controller('42')->execute();

        $this->assertSame('warning', $this->messages[1][0]);
        $this->assertStringStartsWith('The open refunds could not all be looked for', $this->messages[1][1]);
    }

    /**
     * Nothing new, nothing asked, or nothing open: each is said as what it is
     */
    public function testWhatTheLooksDidNotFindIsSaidAsWhatItIs(): void
    {
        $this->refunds = [self::aRefund(1)];
        $this->looks = [self::aRefund(1)->id => [self::aRefund(1), OrderPaymentService::SYNC_DONE]];
        $this->controller('42')->execute();
        $this->assertSame(
            ['notice', 'No open refund of this order has been paid on the ledger yet.'],
            $this->messages[1]
        );

        $this->messages = [];
        $this->looks = [self::aRefund(1)->id => [self::aRefund(1), OrderPaymentService::SYNC_THROTTLED]];
        $this->controller('42')->execute();
        $this->assertSame(
            ['notice', 'The open refunds were looked for moments ago. Try again in a moment.'],
            $this->messages[1]
        );

        $this->messages = $this->looked = [];
        $this->refunds = [self::aRefund(1)->cancelled(1_800_000_100)];
        $this->controller('42')->execute();
        $this->assertSame([], $this->looked);
        $this->assertCount(1, $this->messages);
    }

    /**
     * Without an order, or a readable record on a chain with refunds, nothing is synced or looked at
     */
    public function testNothingIsSyncedWithoutARecordToSyncFor(): void
    {
        $this->refunds = [self::aRefund(1)];
        foreach (['0', '42abc', '', '7'] as $id) {
            $this->controller($id)->execute();
            $this->assertSame(['sales/order/', []], $this->path, $id);
        }
        $this->controller(null)->execute();

        $this->intent = null;
        $this->controller('42')->execute();
        $this->assertSame('sales/order/view', $this->path[0]);

        $this->intent = new InvalidArgumentException('Missing schema_version');
        $this->controller('42')->execute();

        $this->assertSame([], $this->refreshed);
        $this->assertSame([], $this->looked);
        $this->assertSame(array_fill(0, 7, 'error'), array_column($this->messages, 0));
    }

    private static function paid(Refund $refund): Refund
    {
        return $refund->executed(
            str_repeat('C', 64),
            22_475_200,
            1_800_000_300,
            self::$merchant,
            LedgerAmount::native('1.5'),
            Refund::MATCHED_BY_REFERENCE,
            1_800_000_300
        );
    }

    private function controller(?string $orderId): Refresh
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name) => $name === 'order_id' ? $orderId : null
        );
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
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getAuthorization')->willReturn($this->createStub(AuthorizationInterface::class));

        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('getOrderById')->willReturnCallback(
            static fn (int $id): OrderInterface => $id === 42 ? $order : throw new NoSuchEntityException(__('no such order'))
        );
        $orderPayments->method('readPaymentIntent')->willReturnCallback(
            fn (): ?PaymentIntent => $this->intent instanceof InvalidArgumentException ? throw $this->intent : $this->intent
        );
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturnCallback(static fn (string $chain): bool => $chain !== 'STELLAR');
        $facade->method('refresh')->willReturnCallback(function (PaymentIntent $intent): string {
            $this->refreshed[] = $intent;

            return $this->sync instanceof RuntimeException ? throw $this->sync : $this->sync;
        });
        // The order's refunds as payments() lists them: under the payment they return money of
        $facade->method('payments')->willReturnCallback(fn (): array => $this->unreadable ? throw $this->unreadable : ['payments' => [[
            'hash' => str_repeat('A', 64),
            'refunds' => ['requests' => array_map(
                static fn (Refund $refund): array => ['refund' => $refund->toArray(), 'paymentUri' => null],
                $this->refunds
            )],
        ]]]);
        $facade->method('find')->willReturnCallback(function (string $id): ?Refund {
            foreach ($this->refunds as $refund) {
                if ($refund->id === $id) {
                    return $refund;
                }
            }

            return null;
        });
        $facade->method('look')->willReturnCallback(function (Refund $refund): array {
            $this->looked[] = $refund->id;
            $answer = $this->looks[$refund->id] ?? [$refund, OrderPaymentService::SYNC_DONE];

            return $answer instanceof RuntimeException ? throw $answer : $answer;
        });

        return new Refresh($context, $orderPayments, $facade, $this->logger);
    }
}
