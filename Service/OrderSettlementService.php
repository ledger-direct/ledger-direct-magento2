<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Model\Settlement\SettlementResult;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Turns a matched ledger payment into a paid Magento order.
 *
 * "Paid" in Magento means invoiced: an offline-captured invoice is what sets total_paid,
 * clears total_due and makes the order look settled to every report, export and the
 * fulfilment flow. The order then moves to the method's configured settled status, the
 * order confirmation that InitializeCommand held back at placement goes out, and the
 * invoice email with it.
 *
 * The decision whether the delivered amount is enough is the core's {@see SettlementPolicy},
 * so every LedgerDirect plugin calls an order paid under the same conditions; this service
 * acts on that decision.
 *
 * No payment makes an order paid while a refund of its money holds it (LD-0095): the sum a
 * payment settles with still counts what went back, so 60 of 100 paid, 60 refunded and 40
 * arriving would add up to 100. The merchant decides then.
 */
class OrderSettlementService
{
    /**
     * The order status a partial payment, or one in the wrong asset, moves the order to
     *
     * Magento has no partially-paid state, so this is a status under pending_payment (see
     * Setup\Patch\Data\AddPaymentIncompleteStatus): the merchant sees and filters it in the
     * order grid, and Magento's CleanExpiredOrders cron - which filters on the status
     * pending_payment - leaves an order with money on the ledger alone.
     */
    public const PAYMENT_INCOMPLETE_STATUS = 'ledger_direct_payment_incomplete';

    /**
     * The lock of one order's settlement, followed by the order's id; work that must not overlap a
     * settlement takes the same one
     */
    public const LOCK_PREFIX = 'ledger_direct_settle_';

    /**
     * @var SettlementPolicy
     */
    private SettlementPolicy $settlementPolicy;

    /**
     * @var InvoiceService
     */
    private InvoiceService $invoiceService;

    /**
     * @var TransactionFactory
     */
    private TransactionFactory $transactionFactory;

    /**
     * @var OrderSender
     */
    private OrderSender $orderSender;

    /**
     * @var InvoiceSender
     */
    private InvoiceSender $invoiceSender;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var OrderFactory
     */
    private OrderFactory $orderFactory;

    /**
     * @var OrderResource
     */
    private OrderResource $orderResource;

    /**
     * @var RefundHold
     */
    private RefundHold $refundHold;

    /**
     * @param SettlementPolicy $settlementPolicy
     * @param InvoiceService $invoiceService
     * @param TransactionFactory $transactionFactory
     * @param OrderSender $orderSender
     * @param InvoiceSender $invoiceSender
     * @param LoggerInterface $logger
     * @param LockManagerInterface $lockManager
     * @param OrderFactory $orderFactory
     * @param OrderResource $orderResource
     * @param RefundHold $refundHold
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        SettlementPolicy $settlementPolicy,
        InvoiceService $invoiceService,
        TransactionFactory $transactionFactory,
        OrderSender $orderSender,
        InvoiceSender $invoiceSender,
        LoggerInterface $logger,
        LockManagerInterface $lockManager,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        RefundHold $refundHold
    ) {
        $this->settlementPolicy = $settlementPolicy;
        $this->invoiceService = $invoiceService;
        $this->transactionFactory = $transactionFactory;
        $this->orderSender = $orderSender;
        $this->invoiceSender = $invoiceSender;
        $this->logger = $logger;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->refundHold = $refundHold;
    }

    /**
     * Settle the order against its fulfilled intent
     *
     * Idempotent: an order that is already fully invoiced reports SETTLED again without
     * creating a second invoice, so the payment page and the cron may both call this.
     *
     * @param OrderInterface|Order $order
     * @param PaymentIntent $intent a fulfilled intent (hash and amount_paid set)
     * @return SettlementResult
     */
    public function settle(OrderInterface $order, PaymentIntent $intent): SettlementResult
    {
        // One settlement per order at a time, decided on the order as the database has it now
        // and not on the object the caller loaded earlier. Without the lock another run is
        // settling this order: nothing to do, that run reports the result.
        $orderId = (int) $order->getEntityId();
        $lock = self::LOCK_PREFIX . $orderId;

        if (!$this->lockManager->lock($lock, 0)) {
            return new SettlementResult(
                SettlementResult::IN_PROGRESS,
                (string) $intent->amountPaidValue(),
                $intent->amountRequestedValue()
            );
        }

        try {
            $currentOrder = $this->orderFactory->create();
            $this->orderResource->load($currentOrder, $orderId);

            return $this->settleCurrent($currentOrder, $intent);
        } finally {
            $this->lockManager->unlock($lock);
        }
    }

    /**
     * The decision and the booking, under the lock
     *
     * @param Order $order the order as read after taking the lock
     * @param PaymentIntent $intent
     * @return SettlementResult
     */
    private function settleCurrent(Order $order, PaymentIntent $intent): SettlementResult
    {
        $paid = (string) $intent->amountPaidValue();
        $requested = $intent->amountRequestedValue();

        if ((float) $order->getTotalDue() <= 0.0) {
            return new SettlementResult(SettlementResult::SETTLED, $paid, $requested);
        }

        if (!$order->canInvoice()) {
            if ($this->alreadyRecorded($order, $intent)) {
                return new SettlementResult(SettlementResult::NOT_PAYABLE, $paid, $requested);
            }

            $this->logger->warning('LedgerDirect: ledger payment received for an order that can no longer be paid', [
                'order' => $order->getIncrementId(),
                'state' => $order->getState(),
                'hash' => $intent->hash,
            ]);
            $order->getPayment()->setLastTransId($intent->hash);
            $order->addCommentToStatusHistory(__(
                'XRPL payment %1 %2 received (tx %3), but the order can no longer be paid.',
                $paid,
                $intent->baseAsset,
                $intent->hash
            ));
            $order->save();

            return new SettlementResult(SettlementResult::NOT_PAYABLE, $paid, $requested);
        }

        if (!$this->settlementPolicy->isSettled($intent)) {
            $this->recordIncompletePayment($order, $intent, $paid, $requested);

            return new SettlementResult(SettlementResult::UNDERPAID, $paid, $requested);
        }

        if ($this->isHeld($order, $intent)) {
            return new SettlementResult(SettlementResult::HELD, $paid, $requested);
        }

        $this->invoice($order, $intent, $paid);

        return new SettlementResult(SettlementResult::SETTLED, $paid, $requested);
    }

    /**
     * Record a payment that arrived but does not settle the order
     *
     * The order moves to the payment-incomplete status (the state stays pending_payment) and
     * the history says what arrived: a shortfall in the quoted asset, or - decided by the
     * core's SettlementPolicy, never re-derived here - a payment in another token, which
     * credits nothing. The status endpoint settles again on every poll with the same intent,
     * so a hit that was already recorded is not written twice; the newest contributing
     * transaction's hash on the payment is what tells them apart, and a second partial
     * payment gets its own line.
     *
     * @param Order $order
     * @param PaymentIntent $intent
     * @param string $paid
     * @param string $requested
     * @return void
     */
    private function recordIncompletePayment(Order $order, PaymentIntent $intent, string $paid, string $requested): void
    {
        if ($this->alreadyRecorded($order, $intent)) {
            return;
        }

        if ($this->settlementPolicy->isWrongAsset($intent)) {
            $comment = __(
                'XRPL payment of %1 received (tx %2), but not in the requested %3 - it is not credited.',
                $paid,
                $intent->hash,
                $intent->baseAsset
            );
        } else {
            $comment = __(
                'XRPL payment %1 of %2 %3 received (tx %4); the order stays pending.',
                $paid,
                $requested,
                $intent->baseAsset,
                $intent->hash
            );
        }

        $order->getPayment()->setLastTransId($intent->hash);
        $order->setStatus(self::PAYMENT_INCOMPLETE_STATUS);
        $order->addCommentToStatusHistory($comment, self::PAYMENT_INCOMPLETE_STATUS);
        $order->save();
    }

    /**
     * Whether a refund keeps this payment from making the order paid
     *
     * Asked only where "paid" would be set: a partial payment, one in the wrong asset and one on
     * an order that can no longer be paid are recorded as always (LD-0095). A refund table that
     * cannot be read sets nothing to paid either, not on a guess, and says so on every look; the
     * first look that can read it again invoices the order or holds it.
     *
     * A held payment is logged once, not on every run of the cron: its hash goes to the payment's
     * last transaction id, as a partial payment's does, and later looks at it return quietly. The
     * first look after the refund is withdrawn invoices the order.
     *
     * Either way the order has money on the ledger, so it leaves the status pending_payment as a
     * partial payment's order does: Magento's CleanExpiredOrders would cancel it.
     *
     * @param Order $order
     * @param PaymentIntent $intent a settled intent
     * @return bool
     */
    private function isHeld(Order $order, PaymentIntent $intent): bool
    {
        try {
            $hold = $this->refundHold->holdOn($intent, (int) $order->getEntityId());
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refunds of an order could not be read, it is not set to paid', [
                'order' => $order->getIncrementId(),
                'hash' => $intent->hash,
                'exception' => $error->getMessage(),
            ]);

            if ($this->keepFromExpiring($order)) {
                $order->save();
            }

            return true;
        }

        if ($hold === null) {
            return false;
        }

        $recorded = $this->alreadyRecorded($order, $intent);

        if (!$recorded) {
            $this->logger->notice('LedgerDirect: a payment does not set the order paid while a refund holds it', [
                'order' => $order->getIncrementId(),
                'refund' => $hold,
                'hash' => $intent->hash,
            ]);
            $order->getPayment()->setLastTransId($intent->hash);
        }

        if ($this->keepFromExpiring($order) || !$recorded) {
            $order->save();
        }

        return true;
    }

    /**
     * Moves an order still in the status pending_payment to the payment-incomplete one
     *
     * @param Order $order
     * @return bool whether the status changed
     */
    private function keepFromExpiring(Order $order): bool
    {
        if ($order->getStatus() !== Order::STATE_PENDING_PAYMENT) {
            return false;
        }

        $order->setStatus(self::PAYMENT_INCOMPLETE_STATUS);

        return true;
    }

    /**
     * Whether this fulfillment has already been written to the order's history
     *
     * @param Order $order
     * @param PaymentIntent $intent
     * @return bool
     */
    private function alreadyRecorded(Order $order, PaymentIntent $intent): bool
    {
        return $intent->hash !== null && (string) $order->getPayment()->getLastTransId() === $intent->hash;
    }

    /**
     * Invoice the order offline, move it to the settled status and send the held-back emails
     *
     * @param Order $order
     * @param PaymentIntent $intent
     * @param string $paid
     * @return void
     */
    private function invoice(Order $order, PaymentIntent $intent, string $paid): void
    {
        $invoice = $this->invoiceService->prepareInvoice($order);
        // Both are DataObject fields register() reads; the magic setters are avoided on purpose so
        // the call is visible to static analysis and mockable in tests.
        $invoice->setData('requested_capture_case', Invoice::CAPTURE_OFFLINE);
        $invoice->setData('transaction_id', $intent->hash);
        $invoice->register();

        $order->setData('is_in_process', true);
        $order->setState(Order::STATE_PROCESSING)->setStatus($this->settledStatus($order));
        $order->addCommentToStatusHistory(
            __('XRPL payment settled: %1 %2 received (tx %3).', $paid, $intent->baseAsset, $intent->hash),
            $order->getStatus()
        );

        $this->transactionFactory->create()->addObject($invoice)->addObject($order)->save();

        if (!$order->getEmailSent()) {
            $this->orderSender->send($order);
        }
        $this->invoiceSender->send($invoice);
    }

    /**
     * The status configured for a settled order, if it belongs to the processing state
     *
     * @param Order $order
     * @return string
     */
    private function settledStatus(Order $order): string
    {
        $configured = (string) $order->getPayment()->getMethodInstance()->getConfigData('settled_status');
        $allowed = $order->getConfig()->getStateStatuses(Order::STATE_PROCESSING);

        return isset($allowed[$configured])
            ? $configured
            : $order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING);
    }
}
