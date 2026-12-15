<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\PaymentOverview;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Model\RefundServices;
use InvalidArgumentException;
use Magento\Framework\Escaper;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What an executed refund does in the shop (LD-0094, LD-0052, LD-0053): the order's payment keeps
 * a copy of it, and a refund of the order's money becomes an offline credit memo.
 *
 * - **Once.** The core hands an executed refund to one caller for a limited time
 *   (RefundService::claimBooking()). A claim is a lease, and a credit memo is not safe to make twice,
 *   so the order is read under its settlement lock, fresh from the database, and a credit memo that
 *   carries the refund's hash as its transaction id is not made again.
 * - **Only a refund of the order's money credits the order.** Returning a surplus or a wrong token
 *   leaves it alone; the copy is written for every purpose.
 * - **Full or partial is the core's answer,** in tokens. A full refund credits what is left of the
 *   order, whatever it is worth (plan D7): it can be worth more when the customer paid more than
 *   was asked or part was credited by hand. A partial one credits its value in the order's
 *   currency (plan D8). While another executed refund of the order's money waits for its credit
 *   memo, a full one credits its own value too, and the last one what is left: each credit memo
 *   matches its transaction. The credit memo is over that amount only: no item, no shipping,
 *   nothing back to stock. Magento sets the state; the order stays processing while it can still
 *   ship.
 * - **Magento decides whether it can credit**, and what it would refuse is checked first: a
 *   canceled, closed or never invoiced order, nothing left, less left than a partial refund's
 *   value, or an order in another base currency without a rate to its own, books the refund with
 *   the state left as it is, noted once on the refund.
 * - **What cannot be booked for good is ended, not repeated:** an order that is gone, a payment
 *   record that cannot be read or is on another chain, a refund the order's payments do not show.
 *   The note and the log say so. Anything else that fails gives the claim back, and the next run
 *   tries again.
 * - **The copy is written last** and alone (OrderPaymentService::writeRefundCopy()), rebuilt from
 *   the refund table, then one line in the order's history. No mail goes to the customer (D10).
 *
 * Written as the system: Magento stores no user with a credit memo or a history line.
 */
class RefundBooking
{
    /** A credit memo was made; followed by its number, ", state " and the order's state. */
    public const NOTE_CREDIT_MEMO = 'credit memo ';

    /** Appended to a full refund's note while the order stays processing to ship. */
    public const NOTE_CAN_STILL_SHIP = ', order can still ship';

    /** Not a refund of the order's money; followed by the purpose. */
    public const NOTE_NO_STATE_CHANGE = 'no state change for ';

    public const NOTE_ORDER_GONE = 'order not found';

    public const NOTE_NO_PAYMENT_RECORD = 'state unchanged, payment record not readable';

    public const NOTE_NOT_COUNTED = 'state unchanged, the refund is not counted for the order';

    public const NOTE_CANCELED = 'state unchanged, order canceled';

    public const NOTE_CLOSED = 'already closed';

    public const NOTE_NOT_INVOICED = 'state unchanged, order not invoiced';

    public const NOTE_NOTHING_LEFT = 'nothing left to credit';

    /** Magento refuses a credit memo in this state (on hold, payment review); followed by it. */
    public const NOTE_NO_CREDIT_MEMO = 'state unchanged, no credit memo in state ';

    /** Less than the smallest amount Magento books is to be credited. */
    public const NOTE_TOO_SMALL = 'state unchanged, less than 0.01 to credit';

    /** Less is left to credit than a partial refund is worth: the rest, then the refund's value. */
    public const NOTE_SHORT = 'state unchanged, %s left to credit, %s refunded';

    /** The order is in another base currency and carries no rate to its own, which never comes later. */
    public const NOTE_NO_RATE = 'state unchanged, no rate from the base currency to the order currency';

    /**
     * Decimals Magento books amounts in, for every currency (PriceCurrencyInterface::round())
     */
    private const SCALE = 2;

    /**
     * @var RefundServices
     */
    private RefundServices $refundServices;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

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
     * @var CreditmemoFactory
     */
    private CreditmemoFactory $creditmemoFactory;

    /**
     * @var CreditmemoManagementInterface
     */
    private CreditmemoManagementInterface $creditmemos;

    /**
     * @var OrderStatusHistoryInterfaceFactory
     */
    private OrderStatusHistoryInterfaceFactory $historyFactory;

    /**
     * @var OrderStatusHistoryRepositoryInterface
     */
    private OrderStatusHistoryRepositoryInterface $historyRepository;

    /**
     * @var Escaper
     */
    private Escaper $escaper;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param RefundServices $refundServices
     * @param OrderPaymentService $orderPayments
     * @param LockManagerInterface $lockManager
     * @param OrderFactory $orderFactory
     * @param OrderResource $orderResource
     * @param CreditmemoFactory $creditmemoFactory
     * @param CreditmemoManagementInterface $creditmemos
     * @param OrderStatusHistoryInterfaceFactory $historyFactory
     * @param OrderStatusHistoryRepositoryInterface $historyRepository
     * @param Escaper $escaper
     * @param LoggerInterface $logger
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        RefundServices $refundServices,
        OrderPaymentService $orderPayments,
        LockManagerInterface $lockManager,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        CreditmemoFactory $creditmemoFactory,
        CreditmemoManagementInterface $creditmemos,
        OrderStatusHistoryInterfaceFactory $historyFactory,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        Escaper $escaper,
        LoggerInterface $logger
    ) {
        $this->refundServices = $refundServices;
        $this->orderPayments = $orderPayments;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->creditmemoFactory = $creditmemoFactory;
        $this->creditmemos = $creditmemos;
        $this->historyFactory = $historyFactory;
        $this->historyRepository = $historyRepository;
        $this->escaper = $escaper;
        $this->logger = $logger;
    }

    /**
     * Books the refund if it is executed, not booked yet and nobody else is at it
     *
     * Never throws: a refund that cannot be booked must not keep the caller from the others, or
     * from telling a finding.
     *
     * @param Refund $refund
     * @return Refund the refund as it is afterwards
     */
    public function book(Refund $refund): Refund
    {
        try {
            $refunds = $this->refundServices->service($refund->chain);
            $claimed = $refunds->claimBooking($refund->id);
        } catch (Throwable $error) {
            $this->failed($refund, $error);

            return $refund;
        }

        if ($claimed === null) {
            // Not executed, booked already, or another process holds the claim.
            return $refund;
        }

        $orderId = $this->orderId($claimed);
        $lock = $orderId === null ? null : OrderSettlementService::LOCK_PREFIX . $orderId;

        try {
            if ($lock !== null && !$this->lockManager->lock($lock, 0)) {
                // A settlement or another booking is at the order; the next run books this one.
                $this->logger->info('LedgerDirect: the order of an executed refund is busy, it is booked later', [
                    'refund' => $claimed->id,
                    'order' => $claimed->platformReference,
                ]);
                $this->release($refunds, $claimed);

                return $claimed;
            }
        } catch (Throwable $error) {
            $this->failed($claimed, $error);
            $this->release($refunds, $claimed);

            return $claimed;
        }

        try {
            $note = $orderId === null ? $this->orderGone($claimed) : $this->act($refunds, $claimed, $orderId);
            $booked = $refunds->markBooked($claimed, $note);
        } catch (Throwable $error) {
            $this->failed($claimed, $error);
            $this->release($refunds, $claimed);

            return $claimed;
        } finally {
            if ($lock !== null) {
                $this->lockManager->unlock($lock);
            }
        }

        if ($booked === null) {
            // The claim ran out while this was at it, and whoever took over books.
            $this->logger->notice('LedgerDirect: the booking of a refund was overtaken', ['refund' => $claimed->id]);

            return $claimed;
        }

        $this->logger->info('LedgerDirect: refund booked', [
            'refund' => $booked->id,
            'chain' => $booked->chain,
            'network' => $booked->network,
            'order' => $booked->platformReference,
            'purpose' => $booked->purpose,
            'hash' => $booked->executedHash,
            'note' => $note,
        ]);

        return $booked;
    }

    /**
     * On the order as the database has it now, under its lock
     *
     * @param RefundService $refunds
     * @param Refund $refund
     * @param int $orderId
     * @return string what was done, for the refund's booking note
     */
    private function act(RefundService $refunds, Refund $refund, int $orderId): string
    {
        $order = $this->freshOrder($orderId);

        if ($order === null) {
            return $this->orderGone($refund);
        }

        $note = $refund->purpose === Refund::PURPOSE_ORDER_REFUND
            ? $this->credit($refunds, $refund, $order)
            : self::NOTE_NO_STATE_CHANGE . $refund->purpose;

        // After the credit memo: its save writes every column of the payment, the copy as it was
        // loaded under the lock. The copy written here replaces it.
        $this->orderPayments->writeRefundCopy($order->getPayment(), $this->copy($refunds, $refund->platformReference));
        $this->comment($order, $refund, $note);

        return $note;
    }

    /**
     * The credit memo for a refund of the order's money, or why there is none
     *
     * @param RefundService $refunds
     * @param Refund $refund
     * @param Order $order
     * @return string
     */
    private function credit(RefundService $refunds, Refund $refund, Order $order): string
    {
        $intent = $this->intentOf($order);

        if ($intent === null || $intent->chain !== $refund->chain) {
            $this->logger->error('LedgerDirect: executed refund of an order without a readable payment record', [
                'refund' => $refund->id,
                'order' => $order->getIncrementId(),
            ]);

            return self::NOTE_NO_PAYMENT_RECORD;
        }

        // In tokens, against what counted for the order: the order's value can change after the payment.
        $overview = $refunds->overview($intent);

        if ($overview->orderRefundState === PaymentOverview::ORDER_REFUND_NONE) {
            $this->logger->error('LedgerDirect: executed refund that the order\'s payments do not show', [
                'refund' => $refund->id,
                'order' => $order->getIncrementId(),
            ]);

            return self::NOTE_NOT_COUNTED;
        }

        $last = $overview->orderRefundState === PaymentOverview::ORDER_REFUND_FULL
            && !$this->othersAwaitCredit($overview, $refund, $order);
        $made = $this->creditmemoOf($order, (string) $refund->executedHash);

        if ($made !== null) {
            // An earlier try made it and failed after; the claim came back.
            return $this->creditmemoNote($made, (int) $order->getEntityId(), $last);
        }

        $unchanged = $this->whyNoCreditmemo($order);

        if ($unchanged !== null) {
            return $unchanged;
        }

        $left = $this->decimal($order->getBaseTotalPaid())->minus($this->decimal($order->getBaseTotalRefunded()))
            ->toScale(self::SCALE, $this->down());
        $amount = $left;

        if (!$last) {
            $value = $this->valueOf($refund, $intent, $order);
            $amount = $this->inBase($value, $order);

            if ($left->isLessThan($amount)) {
                return sprintf(
                    self::NOTE_SHORT,
                    $left . ' ' . $order->getBaseCurrencyCode(),
                    $value . ' ' . $order->getOrderCurrencyCode()
                );
            }
        }

        if (!$amount->isPositive()) {
            return self::NOTE_TOO_SMALL;
        }

        $creditmemo = $this->creditmemoFor($order, $refund, $amount);

        return $this->creditmemoNote($creditmemo, (int) $order->getEntityId(), $last);
    }

    /**
     * Whether another executed refund of the order's money still waits for its credit memo
     *
     * Read from the overview that said full: it counts the same refunds. An order's refunds are
     * booked one at a time under its lock, so the last one sees none waiting. One whose credit memo
     * was made by a booking that failed after it waits for its booking only: it credits nothing
     * more when that is tried again, so it keeps no other refund from crediting what is left.
     *
     * @param PaymentOverview $overview
     * @param Refund $refund
     * @param Order $order
     * @return bool
     */
    private function othersAwaitCredit(PaymentOverview $overview, Refund $refund, Order $order): bool
    {
        foreach ($overview->payments as $payment) {
            foreach ($payment->inQuotedAsset ? $payment->refunds : [] as $other) {
                if ($other->id !== $refund->id
                    && $other->purpose === Refund::PURPOSE_ORDER_REFUND
                    && $other->isExecuted()
                    && !$other->isBooked()
                    && $this->creditmemoOf($order, (string) $other->executedHash) === null
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Why Magento would make no credit memo for the order; null when it would
     *
     * @param Order $order
     * @return string|null
     */
    private function whyNoCreditmemo(Order $order): ?string
    {
        if ($order->isCanceled()) {
            return self::NOTE_CANCELED;
        }

        if ($order->getState() === Order::STATE_CLOSED) {
            return self::NOTE_CLOSED;
        }

        if (!$this->decimal($order->getBaseTotalPaid())->isPositive()) {
            return self::NOTE_NOT_INVOICED;
        }

        if (!$order->canCreditmemo()) {
            $left = $this->decimal($order->getBaseTotalPaid())->minus($this->decimal($order->getBaseTotalRefunded()));

            return $left->toScale(self::SCALE, $this->down())->isPositive()
                ? self::NOTE_NO_CREDIT_MEMO . $order->getState()
                : self::NOTE_NOTHING_LEFT;
        }

        if ((string) $order->getBaseCurrencyCode() !== (string) $order->getOrderCurrencyCode()
            && !$this->decimal($order->getBaseToOrderRate())->isPositive()
        ) {
            return self::NOTE_NO_RATE;
        }

        return null;
    }

    /**
     * The refund's value in the order's currency (plan D8)
     *
     * The value the merchant stated in the order's currency when there is one and the ledger
     * delivered what was asked; else the tokens delivered at the order's own rate, grand total
     * over tokens requested. An execution of another amount (the core's deviation `amount`) is
     * worth what it delivered, not what was stated. Rounded down to what Magento books, so a
     * refund never credits more than it is worth.
     *
     * @param Refund $refund
     * @param PaymentIntent $intent
     * @param Order $order
     * @return BigDecimal
     */
    private function valueOf(Refund $refund, PaymentIntent $intent, Order $order): BigDecimal
    {
        $currency = strtoupper((string) $order->getOrderCurrencyCode());

        if ($refund->fiatAmount !== null
            && strtoupper((string) $refund->fiatCurrency) === $currency
            && !in_array(Refund::DEVIATION_AMOUNT, $refund->deviations, true)
        ) {
            return BigDecimal::of($refund->fiatAmount)->toScale(self::SCALE, $this->down());
        }

        $delivered = BigDecimal::of(($refund->delivered ?? $refund->amount)->value);

        return $delivered->multipliedBy($this->decimal($order->getGrandTotal()))
            ->dividedBy(BigDecimal::of($intent->amountRequestedValue()), self::SCALE, $this->down());
    }

    /**
     * An amount in the order's currency in the base currency, rounded down
     *
     * A credit memo's adjustment is a base amount; Magento derives the order-currency value from
     * it with base_to_order_rate.
     *
     * @param BigDecimal $value
     * @param Order $order
     * @return BigDecimal
     */
    private function inBase(BigDecimal $value, Order $order): BigDecimal
    {
        if ((string) $order->getBaseCurrencyCode() === (string) $order->getOrderCurrencyCode()) {
            return $value;
        }

        $rate = $this->decimal($order->getBaseToOrderRate());

        if (!$rate->isPositive()) {
            throw new InvalidArgumentException('The order has no rate from its base currency to its own.');
        }

        return $value->dividedBy($rate, self::SCALE, $this->down());
    }

    /**
     * An offline credit memo over the amount alone
     *
     * Every item at quantity 0, since no quantities at all would credit every item; shipping at 0,
     * since none would credit all of it. Nothing goes back to stock.
     *
     * A bundle whose children are priced on their own gets its invoiced quantity from Magento
     * whatever the quantities say (CreditmemoFactory::getQtyToRefund()). Such a line counts for
     * no total, so every line is set back to 0 after: Magento drops lines at 0 when it refunds.
     *
     * @param Order $order
     * @param Refund $refund
     * @param BigDecimal $base
     * @return Creditmemo
     */
    private function creditmemoFor(Order $order, Refund $refund, BigDecimal $base): Creditmemo
    {
        $quantities = [];
        foreach ($order->getAllItems() as $item) {
            if (!$item->getParentItemId()) {
                $quantities[(int) $item->getItemId()] = 0;
            }
        }

        $creditmemo = $this->creditmemoFactory->createByOrder($order, [
            'qtys' => $quantities,
            'shipping_amount' => 0,
            'adjustment_positive' => (string) $base,
            'adjustment_negative' => 0,
        ]);
        foreach ($creditmemo->getAllItems() as $line) {
            $line->setQty(0);
        }
        $creditmemo->setData('total_qty', 0);
        $creditmemo->setTransactionId((string) $refund->executedHash);
        $creditmemo->addComment(sprintf(
            'LedgerDirect: refund of %s, %s, transaction %s',
            $this->delivered($refund),
            $refund->purpose,
            $refund->executedHash
        ));

        // Saves the credit memo and the order it was made from: the one read above.
        $this->creditmemos->refund($creditmemo, true);

        return $creditmemo;
    }

    /**
     * The note for a credit memo, with the order's state as the database has it afterwards
     *
     * @param Creditmemo $creditmemo
     * @param int $orderId
     * @param bool $full
     * @return string
     */
    private function creditmemoNote(Creditmemo $creditmemo, int $orderId, bool $full): string
    {
        $after = $this->freshOrder($orderId);
        $state = $after === null ? 'unknown' : (string) $after->getState();
        $note = self::NOTE_CREDIT_MEMO . $creditmemo->getIncrementId() . ($full ? '' : ', partial')
            . ', state ' . $state;

        return $full && $after !== null && $after->canShip() ? $note . self::NOTE_CAN_STILL_SHIP : $note;
    }

    /**
     * The credit memo an earlier try made for this execution
     *
     * @param Order $order
     * @param string $hash
     * @return Creditmemo|null
     */
    private function creditmemoOf(Order $order, string $hash): ?Creditmemo
    {
        $creditmemos = $order->getCreditmemosCollection();

        foreach ($creditmemos === false ? [] : $creditmemos as $creditmemo) {
            if ($hash !== '' && $creditmemo->getTransactionId() === $hash) {
                return $creditmemo;
            }
        }

        return null;
    }

    /**
     * One line in the order's history, alone: saving the order would write what it was loaded with
     *
     * @param Order $order
     * @param Refund $refund
     * @param string $note
     * @return void
     */
    private function comment(Order $order, Refund $refund, string $note): void
    {
        $status = (string) ($this->freshOrder((int) $order->getEntityId()) ?? $order)->getStatus();
        $comment = $this->historyFactory->create();
        $comment->setParentId((int) $order->getEntityId());
        $comment->setEntityName('order');
        $comment->setStatus($status);
        $comment->setComment((string) $this->escaper->escapeHtml(sprintf(
            'LedgerDirect: refund of %s executed on the ledger (%s, %s): %s.',
            $this->delivered($refund),
            $refund->purpose,
            $refund->executedHash,
            $note
        )));
        $comment->setIsCustomerNotified(0);
        $comment->setIsVisibleOnFront(0);
        $this->historyRepository->save($comment);
    }

    /**
     * Every executed refund filed under the order, by refund id (LD-0094 OP1)
     *
     * The hash that paid it, what it delivered, in which asset, for which purpose and when. Read
     * whole from the refund table each time, so two bookings of one order cannot overwrite each
     * other's entry with an older list of their own.
     *
     * @param RefundService $refunds
     * @param string $platformReference
     * @return array<string, array<string, string|null>>
     */
    private function copy(RefundService $refunds, string $platformReference): array
    {
        $copy = [];

        foreach ($refunds->findByPlatformReference($platformReference) as $refund) {
            if (!$refund->isExecuted()) {
                continue;
            }

            $delivered = $refund->delivered ?? $refund->amount;

            $copy[$refund->id] = [
                'hash' => $refund->executedHash,
                'amount' => $delivered->value,
                // A token by its code and issuer as the ledger names them; the chain's own asset by its name.
                'currency' => $delivered->currency ?? ChainCatalog::chain($refund->chain)->nativeAsset,
                'issuer' => $delivered->issuer,
                'purpose' => $refund->purpose,
                'executed_at' => $refund->executedAt === null ? null : gmdate(DATE_ATOM, $refund->executedAt),
            ];
        }

        return $copy;
    }

    /**
     * The order, read from the database and not from the repository's cache; null when it is gone
     *
     * @param int $orderId
     * @return Order|null
     */
    private function freshOrder(int $orderId): ?Order
    {
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);

        return $order->getEntityId() ? $order : null;
    }

    /**
     * The order's payment record; null when it has none or one that cannot be read
     *
     * @param Order $order
     * @return PaymentIntent|null
     */
    private function intentOf(Order $order): ?PaymentIntent
    {
        try {
            return $this->orderPayments->readPaymentIntent($order);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
    }

    /**
     * The note for a refund whose order does not exist, logged
     *
     * @param Refund $refund
     * @return string
     */
    private function orderGone(Refund $refund): string
    {
        $this->logger->warning('LedgerDirect: executed refund of an order that does not exist', [
            'refund' => $refund->id,
            'order' => $refund->platformReference,
        ]);

        return self::NOTE_ORDER_GONE;
    }

    /**
     * Gives the claim back, so the next run books the refund
     *
     * @param RefundService $refunds
     * @param Refund $claimed
     * @return void
     */
    private function release(RefundService $refunds, Refund $claimed): void
    {
        try {
            $refunds->releaseBooking($claimed);
        } catch (Throwable $error) {
            // The claim runs out by itself; until then nobody books this refund.
            $this->failed($claimed, $error);
        }
    }

    /**
     * Logs a booking that failed and is tried again
     *
     * @param Refund $refund
     * @param Throwable $error
     * @return void
     */
    private function failed(Refund $refund, Throwable $error): void
    {
        $this->logger->error('LedgerDirect: an executed refund could not be booked, the next run tries again', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'order' => $refund->platformReference,
            'exception' => $error->getMessage(),
        ]);
    }

    /**
     * The order's entity id a refund is filed under; null for anything else
     *
     * @param Refund $refund
     * @return int|null
     */
    private function orderId(Refund $refund): ?int
    {
        return preg_match('/^[1-9]\d{0,9}\z/', $refund->platformReference) === 1
            ? (int) $refund->platformReference
            : null;
    }

    /**
     * What the refund delivered, with its asset
     *
     * @param Refund $refund
     * @return string
     */
    private function delivered(Refund $refund): string
    {
        $delivered = $refund->delivered ?? $refund->amount;

        return $delivered->value . ' ' . ($delivered->currency ?? ChainCatalog::chain($refund->chain)->nativeAsset);
    }

    /**
     * Rounding towards zero, under the name the shop's brick/math has: DOWN before 0.15, Down from it
     *
     * @return RoundingMode
     */
    private function down(): RoundingMode
    {
        return constant(RoundingMode::class . '::' . (defined(RoundingMode::class . '::Down') ? 'Down' : 'DOWN'));
    }

    /**
     * A stored amount as a decimal; nothing stored is zero
     *
     * @param mixed $value
     * @return BigDecimal
     */
    private function decimal(mixed $value): BigDecimal
    {
        return BigDecimal::of(number_format((float) $value, 4, '.', ''));
    }
}
