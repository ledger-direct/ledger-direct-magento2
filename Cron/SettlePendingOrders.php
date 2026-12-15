<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Cron;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Helper\SystemConfig;
use Hardcastle\LedgerDirect\Model\PaymentMethods;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\OrderSettlementService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Settles LedgerDirect orders whose payment arrived while nobody was looking at the payment
 * page. Without this, an order is only ever synced when the customer's page polls - a
 * customer who closes the tab after sending would never see their order confirmed.
 *
 * The configured receiving account is synced on every run, then one node request per further
 * receiving account and network of the open orders, then every open order matched
 * against the local transaction table - not one sync per order. Unthrottled: this is the
 * safety net on its own schedule, the throttle is for the payment page that anyone can poll.
 *
 * Which further accounts to sync is read from the open orders themselves, not only from the
 * configuration: a shop with a test phase has orders on both networks, and an order quoted
 * against an earlier receiving address still has to settle after the merchant changed it.
 *
 * Refunds come first (plan §11, LD-0054, LD-0096), each phase on its own, so a refund that cannot
 * be looked after keeps no order from settling:
 *
 * 1. the core looks after every followed-up paying account; executions are booked;
 * 2. the orders whose refund of their money is followed up are named, in any state;
 * 3. the open orders are loaded, after the bookings, so no order read before one is saved;
 * 4. the receiving accounts are synced: configured, of open orders and of followed-up orders;
 * 5. the core looks for payments after a refund, in what the sync stored;
 * 6. open orders are matched and settled; a refund holds an order (OrderSettlementService).
 */
class SettlePendingOrders
{
    /**
     * @var CollectionFactory
     */
    private CollectionFactory $orderCollectionFactory;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPaymentService;

    /**
     * @var OrderSettlementService
     */
    private OrderSettlementService $settlementService;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var SystemConfig
     */
    private SystemConfig $systemConfig;

    /**
     * @var PaymentMethods
     */
    private PaymentMethods $paymentMethods;

    /**
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @param CollectionFactory $orderCollectionFactory
     * @param OrderPaymentService $orderPaymentService
     * @param OrderSettlementService $settlementService
     * @param LoggerInterface $logger
     * @param SystemConfig $systemConfig
     * @param PaymentMethods $paymentMethods
     * @param RefundFacade $refunds
     */
    public function __construct(
        CollectionFactory $orderCollectionFactory,
        OrderPaymentService $orderPaymentService,
        OrderSettlementService $settlementService,
        LoggerInterface $logger,
        SystemConfig $systemConfig,
        PaymentMethods $paymentMethods,
        RefundFacade $refunds
    ) {
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->orderPaymentService = $orderPaymentService;
        $this->settlementService = $settlementService;
        $this->logger = $logger;
        $this->systemConfig = $systemConfig;
        $this->paymentMethods = $paymentMethods;
        $this->refunds = $refunds;
    }

    /**
     * Sync each receiving account once, then match and settle every order still waiting for its payment
     *
     * @return void
     */
    public function execute(): void
    {
        $refunds = $this->lookAfterRefunds();

        try {
            $followedUp = $this->refunds->followedUpOrders();
        } catch (Throwable $exception) {
            $followedUp = [];
            $this->phaseFailed($refunds, 'orders with a followed-up refund', $exception);
        }

        $orders = $this->orderCollectionFactory->create();
        // The payment-incomplete status lives under the same state, so those orders are included.
        $orders->join(['payment' => 'sales_order_payment'], 'main_table.entity_id = payment.parent_id', [])
            ->addFieldToFilter('payment.method', ['in' => $this->paymentMethods->codes()])
            ->addFieldToFilter('main_table.state', Order::STATE_PENDING_PAYMENT);

        // The configured receiving account of every chain is synced on every run, open orders or
        // not: a payment on an order the merchant has already cancelled would otherwise never
        // reach the transaction table - and the order's Payment Information - until some other
        // order on the account happened to trigger a sync. One node request per account.
        $accounts = [];
        foreach ($this->paymentMethods->supportedChains() as $chain) {
            $configuredAccount = $this->systemConfig->getDestinationAccount($chain);
            if ($configuredAccount !== '') {
                $configuredNetwork = $this->systemConfig->getNetwork($chain);
                $accounts[$chain . '|' . $configuredNetwork . '|' . $configuredAccount] = [
                    $chain,
                    $configuredAccount,
                    $configuredNetwork,
                ];
            }
        }
        $matchable = [];

        /** @var Order $order */
        foreach ($orders as $order) {
            $intent = $this->readIntent($order);

            if ($intent === null) {
                continue;
            }

            $accounts[$intent->chain . '|' . $intent->network . '|' . $intent->destinationAccount] = [
                $intent->chain,
                $intent->destinationAccount,
                $intent->network,
            ];
            $matchable[] = $order;
        }

        // Closed and canceled orders too: a payment after the refund arrives on any of them.
        foreach ($followedUp as $intent) {
            $accounts[$intent->chain . '|' . $intent->network . '|' . $intent->destinationAccount] = [
                $intent->chain,
                $intent->destinationAccount,
                $intent->network,
            ];
        }

        foreach ($accounts as [$chain, $account, $network]) {
            try {
                $this->orderPaymentService->syncLedger($chain, $account, $network, false);
            } catch (Throwable $exception) {
                // One account must not stop the others or the settlement: its orders match what is stored.
                $this->logger->error('LedgerDirect: ledger sync failed, matching against stored transactions', [
                    'chain' => $chain,
                    'destination_account' => $account,
                    'network' => $network,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        try {
            $refunds['payments_after_refund'] = $this->refunds->lookForPaymentsAfter($followedUp);
        } catch (Throwable $exception) {
            $this->phaseFailed($refunds, 'payments after a refund', $exception);
        }

        $settled = 0;

        foreach ($matchable as $order) {
            try {
                $intent = $this->orderPaymentService->matchOrder($order);

                if ($intent !== null && $this->settlementService->settle($order, $intent)->isSettled()) {
                    ++$settled;
                }
            } catch (Throwable $exception) {
                // One order must not stop the others; the next run retries it.
                $this->logger->error('LedgerDirect: settling order failed', [
                    'order' => $order->getIncrementId(),
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        $this->logger->info('LedgerDirect: scheduled settlement run', [
            'accounts_synced' => count($accounts),
            'checked' => count($matchable),
            'settled' => $settled,
            'refunds' => $refunds,
        ]);
    }

    /**
     * Phase 1: what the core found on the followed-up paying accounts, and what was booked
     *
     * @return array<string, int> the summary the log line carries, payments_after_refund still 0
     */
    private function lookAfterRefunds(): array
    {
        $refunds = ['accounts' => 0, 'incomplete' => 0, 'executed' => 0, 'findings' => 0, 'unreachable' => 0,
            'booked' => 0, 'failed' => 0];

        try {
            $refunds = $this->refunds->lookAfterWatched() + $refunds;
        } catch (Throwable $exception) {
            $this->phaseFailed($refunds, 'refunds', $exception);
        }

        return $refunds + ['payments_after_refund' => 0];
    }

    /**
     * A refund phase that failed as a whole: logged and counted, and the run goes on
     *
     * @param array $refunds the summary of the run's refunds
     * @param string $phase
     * @param Throwable $exception
     * @return void
     */
    private function phaseFailed(array &$refunds, string $phase, Throwable $exception): void
    {
        ++$refunds['failed'];
        $this->logger->error('LedgerDirect: a refund phase of the scheduled run failed, the others go on', [
            'phase' => $phase,
            'exception' => $exception->getMessage(),
        ]);
    }

    /**
     * The order's stored intent, or null (logged) when it has none or an unreadable one
     *
     * @param Order $order
     * @return PaymentIntent|null
     */
    private function readIntent(Order $order): ?PaymentIntent
    {
        try {
            return $this->orderPaymentService->readPaymentIntent($order);
        } catch (Throwable $exception) {
            $this->logger->error('LedgerDirect: open order with an unreadable payment record skipped', [
                'order' => $order->getIncrementId(),
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
