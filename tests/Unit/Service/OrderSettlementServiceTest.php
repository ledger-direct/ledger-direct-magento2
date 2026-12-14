<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Model\Settlement\SettlementResult;
use Hardcastle\LedgerDirect\Service\OrderSettlementService;
use Hardcastle\LedgerDirect\Service\RefundHold;
use Magento\Framework\DB\Transaction;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\Service\InvoiceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrderSettlementServiceTest extends TestCase
{
    /** @var InvoiceService|MockObject */
    private $invoiceService;

    /** @var Transaction|MockObject */
    private $transaction;

    /** @var OrderSender|MockObject */
    private $orderSender;

    /** @var InvoiceSender|MockObject */
    private $invoiceSender;

    /** @var LoggerInterface|MockObject */
    private $logger;

    private OrderSettlementService $service;

    /** @var TransactionFactory|MockObject */
    private $transactionFactory;

    /** @var OrderResource|MockObject */
    private $orderResource;

    /** @var Order|MockObject the order as the database has it */
    private $currentOrder;

    /** @var RefundHold|MockObject */
    private $refundHold;

    protected function setUp(): void
    {
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->transaction = $this->createMock(Transaction::class);
        $this->transaction->method('addObject')->willReturnSelf();
        $this->transactionFactory = $this->createMock(TransactionFactory::class);
        $this->transactionFactory->method('create')->willReturn($this->transaction);
        $this->orderSender = $this->createMock(OrderSender::class);
        $this->invoiceSender = $this->createMock(InvoiceSender::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->orderResource = $this->createMock(OrderResource::class);
        $this->refundHold = $this->createMock(RefundHold::class);
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);
        $this->service = $this->serviceWith($lockManager);
    }

    private function serviceWith(LockManagerInterface $lockManager): OrderSettlementService
    {
        // The service re-reads the order under the lock; the order given last is what the database has.
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn () => $this->currentOrder);

        return new OrderSettlementService(
            new SettlementPolicy(),
            $this->invoiceService,
            $this->transactionFactory,
            $this->orderSender,
            $this->invoiceSender,
            $this->logger,
            $lockManager,
            $orderFactory,
            $this->orderResource,
            $this->refundHold
        );
    }

    public function testOneSettlementAtATimeAndTheLockIsReleased(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $order->method('setState')->willReturnSelf();
        $this->invoiceService->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects($this->once())->method('lock')->with('ledger_direct_settle_42', 0)->willReturn(true);
        $lockManager->expects($this->once())->method('unlock')->with('ledger_direct_settle_42');

        $this->assertTrue($this->serviceWith($lockManager)->settle($order, $this->paidIntent())->isSettled());
    }

    public function testTheLockIsReleasedWhenTheBookingFails(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $this->invoiceService->method('prepareInvoice')->willThrowException(new \RuntimeException('boom'));
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);
        $lockManager->expects($this->once())->method('unlock');

        $this->expectException(\RuntimeException::class);
        $this->serviceWith($lockManager)->settle($order, $this->paidIntent());
    }

    public function testAnOrderLockedByAnotherRunIsLeftToThatRun(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $lockManager->expects($this->never())->method('unlock');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $result = $this->serviceWith($lockManager)->settle($order, $this->paidIntent());

        $this->assertSame(SettlementResult::IN_PROGRESS, $result->getStatus());
        $this->assertFalse($result->isSettled());
    }

    public function testTheDecisionRestsOnTheOrderAsTheDatabaseHasItNow(): void
    {
        $loadedEarlier = $this->givenOrder(canInvoice: true);
        $current = $this->givenOrder(canInvoice: false, totalDue: 0.0);
        $this->orderResource->expects($this->once())->method('load')->with($current, 42);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->assertTrue($this->service->settle($loadedEarlier, $this->paidIntent())->isSettled());
    }

    private function paidIntent(): PaymentIntent
    {
        return $this->xrpIntent(39.0)->withFulfillment('HASH', 39.0, 'CTID');
    }

    public function testAFullPaymentIsInvoicedOfflineAndMovesTheOrderToTheSettledStatus(): void
    {
        $order = $this->givenOrder(canInvoice: true, settledStatus: 'processing');
        $invoice = $this->createMock(Invoice::class);
        $invoiceData = [];
        $invoice->method('setData')->willReturnCallback(function ($key, $value) use (&$invoiceData, $invoice) {
            $invoiceData[$key] = $value;

            return $invoice;
        });
        $invoice->expects($this->once())->method('register');
        $this->invoiceService->expects($this->once())->method('prepareInvoice')->with($order)->willReturn($invoice);

        $order->expects($this->once())->method('setData')->with('is_in_process', true)->willReturnSelf();
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING)->willReturnSelf();
        $order->expects($this->once())->method('setStatus')->with('processing')->willReturnSelf();
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn ($c): bool => str_contains((string) $c, 'settled')), $this->anything());
        $this->transaction->expects($this->once())->method('save');
        $this->orderSender->expects($this->once())->method('send')->with($order);
        $this->invoiceSender->expects($this->once())->method('send')->with($invoice);

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0, 'CTID'));

        $this->assertTrue($result->isSettled());
        $this->assertSame('100', $result->getAmountPaid());
        $this->assertSame('100', $result->getAmountRequested());
        $this->assertSame(
            ['requested_capture_case' => Invoice::CAPTURE_OFFLINE, 'transaction_id' => 'HASH'],
            $invoiceData,
            'captured offline, referencing the ledger transaction'
        );
    }

    /**
     * settled_status is merchant configuration; a status that does not belong to the processing
     * state must not be applied blindly.
     */
    public function testAnUnknownSettledStatusFallsBackToTheProcessingDefault(): void
    {
        $order = $this->givenOrder(canInvoice: true, settledStatus: 'nonsense');
        $this->invoiceService->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $order->method('setState')->willReturnSelf();
        $order->expects($this->once())->method('setStatus')->with('processing')->willReturnSelf();

        $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));
    }

    /**
     * A shortfall moves the order to the payment-incomplete status - visible in the grid,
     * spared by Magento's pending-payment cron - and says in the history what arrived.
     */
    public function testAnUnderpaymentMovesTheOrderToThePaymentIncompleteStatusWithoutAnInvoice(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $order->expects($this->once())->method('setStatus')
            ->with(OrderSettlementService::PAYMENT_INCOMPLETE_STATUS)->willReturnSelf();
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with(
                $this->callback(static fn ($c): bool => str_contains((string) $c, '0.84 of 26.75411 XRP')),
                OrderSettlementService::PAYMENT_INCOMPLETE_STATUS
            );
        $order->getPayment()->expects($this->once())->method('setLastTransId')->with('HASH');
        $order->expects($this->once())->method('save');

        $result = $this->service->settle($order, $this->xrpIntent(26.75411)->withFulfillment('HASH', 0.84));

        $this->assertSame(SettlementResult::UNDERPAID, $result->getStatus());
        $this->assertSame('0.84', $result->getAmountPaid());
    }

    /**
     * The status endpoint settles again on every poll with the same intent; the history
     * must not fill up with the same line.
     */
    public function testARecordedUnderpaymentIsNotWrittenTwice(): void
    {
        $order = $this->givenOrder(canInvoice: true, lastTransId: 'HASH');
        $order->expects($this->never())->method('setStatus');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $order->expects($this->never())->method('save');

        $result = $this->service->settle($order, $this->xrpIntent(26.75411)->withFulfillment('HASH', 0.84));

        $this->assertSame(SettlementResult::UNDERPAID, $result->getStatus());
    }

    /**
     * A second partial payment is a new transaction, and gets its own line.
     */
    public function testASecondPartialPaymentIsRecordedAgain(): void
    {
        $order = $this->givenOrder(canInvoice: true, lastTransId: 'FIRST');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn ($c): bool => str_contains((string) $c, '10 of 26.75411 XRP')), $this->anything());
        $order->getPayment()->expects($this->once())->method('setLastTransId')->with('SECOND');

        $this->service->settle($order, $this->xrpIntent(26.75411)->withFulfillment('SECOND', 10.0));
    }

    public function testAPaymentInAnotherTokenIsRecordedAsNotCredited(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $order->expects($this->once())->method('setStatus')
            ->with(OrderSettlementService::PAYMENT_INCOMPLETE_STATUS)->willReturnSelf();
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with(
                $this->callback(static fn ($c): bool => str_contains((string) $c, 'not in the requested RLUSD')),
                OrderSettlementService::PAYMENT_INCOMPLETE_STATUS
            );

        $rlusd = ['currency' => '524C555344000000000000000000000000000000', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV', 'value' => '1.16'];
        $usdc = ['currency' => '5553444300000000000000000000000000000000', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', 'value' => '1.16'];
        $intent = PaymentIntent::quote('rlusd-payment', 'XRPL', 'testnet', 'RLUSD', 'USD', 'RLUSD/USD', 1.0, $rlusd, 'rMerchant', 7)
            ->withFulfillment('HASH', $usdc);

        $result = $this->service->settle($order, $intent);

        $this->assertSame(SettlementResult::UNDERPAID, $result->getStatus());
    }

    /**
     * A payment that arrives after Magento's pending-payment cron cancelled the order must not
     * resurrect it - it is money the merchant has to deal with by hand, so it is logged loudly.
     */
    public function testAPaymentForAnOrderThatCannotBeInvoicedIsRecordedButNotSettled(): void
    {
        $order = $this->givenOrder(canInvoice: false);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->logger->expects($this->once())->method('warning');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn ($c): bool => str_contains((string) $c, 'can no longer be paid')));
        $order->expects($this->once())->method('save');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::NOT_PAYABLE, $result->getStatus());
    }

    public function testAPaymentForAnUnpayableOrderIsRecordedOnlyOnce(): void
    {
        $order = $this->givenOrder(canInvoice: false, lastTransId: 'HASH');
        $this->logger->expects($this->never())->method('warning');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::NOT_PAYABLE, $result->getStatus());
    }

    /**
     * The payment page and the cron may both settle the same order; the second call must not
     * create a second invoice.
     */
    public function testAnAlreadyPaidOrderIsReportedSettledWithoutASecondInvoice(): void
    {
        $order = $this->givenOrder(canInvoice: false, totalDue: 0.0);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertTrue($result->isSettled());
    }

    /**
     * LD-0095, the deferred #125 finding: 60 of 100 paid, 60 refunded, 40 arriving. The sum still
     * counts what went back, so it reaches 100, and the order must not be invoiced. The payment is
     * logged once and its hash stored, with no history line of the plugin's own.
     */
    public function testAPaymentThatCompletesAPartlyRefundedOrderDoesNotInvoiceIt(): void
    {
        $order = $this->givenOrder(canInvoice: true, lastTransId: 'FIRST');
        $this->refundHold->expects($this->once())->method('holdOn')->with($this->anything(), 42)
            ->willReturn(PaymentStatus::HOLD_EXECUTED);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $order->expects($this->never())->method('setStatus');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $order->getPayment()->expects($this->once())->method('setLastTransId')->with('SECOND');
        $order->expects($this->once())->method('save');
        $this->logger->expects($this->once())->method('notice')
            ->with($this->stringContains('refund holds it'), $this->callback(static fn (array $c): bool => $c['refund'] === 'executed'));

        // The sync stores the sum of what arrived and the newest hash.
        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('SECOND', 100.0));

        $this->assertSame(SettlementResult::HELD, $result->getStatus());
        $this->assertFalse($result->isSettled());
    }

    public function testAHeldPaymentIsLoggedOnlyOnce(): void
    {
        $order = $this->givenOrder(canInvoice: true, lastTransId: 'HASH');
        $this->refundHold->method('holdOn')->willReturn(PaymentStatus::HOLD_OPEN);
        $order->expects($this->never())->method('save');
        $this->logger->expects($this->never())->method('notice');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::HELD, $result->getStatus());
    }

    /**
     * LD-0095 OP3: a refund table that cannot be read sets nothing to paid, on every look
     */
    public function testAnUnreadableRefundTableSetsNothingToPaid(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $this->refundHold->method('holdOn')->willThrowException(new \RuntimeException('table gone'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('not set to paid'));

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::HELD, $result->getStatus());
    }

    /**
     * Only "paid" is held back: a partial payment is recorded as always, without asking
     */
    /**
     * Magento's CleanExpiredOrders cancels by the status pending_payment; a held order has money
     * on the ledger, as a partial payment's order has
     */
    public function testAHeldOrderLeavesTheStatusThatExpires(): void
    {
        $order = $this->givenOrder(canInvoice: true, status: Order::STATE_PENDING_PAYMENT);
        $this->refundHold->method('holdOn')->willReturn(PaymentStatus::HOLD_OPEN);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $order->expects($this->once())->method('setStatus')->with(OrderSettlementService::PAYMENT_INCOMPLETE_STATUS);
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $order->expects($this->once())->method('save');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::HELD, $result->getStatus());
    }

    public function testAnUnreadableRefundTableLeavesTheStatusThatExpiresToo(): void
    {
        $order = $this->givenOrder(canInvoice: true, status: Order::STATE_PENDING_PAYMENT);
        $this->refundHold->method('holdOn')->willThrowException(new \RuntimeException('table gone'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $order->getPayment()->expects($this->never())->method('setLastTransId');
        $order->expects($this->once())->method('setStatus')->with(OrderSettlementService::PAYMENT_INCOMPLETE_STATUS);
        $order->expects($this->once())->method('save');

        $result = $this->service->settle($order, $this->xrpIntent(100.0)->withFulfillment('HASH', 100.0));

        $this->assertSame(SettlementResult::HELD, $result->getStatus());
    }

    public function testAPartialPaymentIsRecordedWithoutAskingForAHold(): void
    {
        $order = $this->givenOrder(canInvoice: true);
        $this->refundHold->expects($this->never())->method('holdOn');
        $order->method('setStatus')->willReturnSelf();

        $result = $this->service->settle($order, $this->xrpIntent(26.75411)->withFulfillment('HASH', 0.84));

        $this->assertSame(SettlementResult::UNDERPAID, $result->getStatus());
    }

    /**
     * @return Order|MockObject
     */
    private function givenOrder(
        bool $canInvoice,
        string $settledStatus = 'processing',
        float $totalDue = 39.0,
        ?string $lastTransId = null,
        string $status = 'processing'
    ) {
        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->with('settled_status')->willReturn($settledStatus);
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethodInstance')->willReturn($method);
        $payment->method('getLastTransId')->willReturn($lastTransId);

        $config = $this->createMock(Config::class);
        $config->method('getStateStatuses')->with(Order::STATE_PROCESSING)->willReturn(['processing' => 'Processing']);
        $config->method('getStateDefaultStatus')->with(Order::STATE_PROCESSING)->willReturn('processing');

        $order = $this->createMock(Order::class);
        $order->method('getTotalDue')->willReturn($totalDue);
        $order->method('canInvoice')->willReturn($canInvoice);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getConfig')->willReturn($config);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getStatus')->willReturn($status);
        $order->method('getEmailSent')->willReturn(null);
        $order->method('getEntityId')->willReturn(42);
        $this->currentOrder = $order;

        return $order;
    }

    private function xrpIntent(float $requested): PaymentIntent
    {
        return PaymentIntent::quote('xrp-payment', 'XRPL', 'testnet', 'XRP', 'USD', 'XRP/USD', 1.45, $requested, 'rMerchant', 114729);
    }
}
