<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Brick\Math\BigDecimal;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\PaymentOverview;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerTransaction;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\RefundServices;
use InvalidArgumentException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Magento side of a refund: from an order and what a user typed to the core's request, and
 * from a refund's id to the chain it is on. The REST routes and the admin pages are thin entries
 * in front of it.
 *
 * Which refund may exist, where it may go and what executes it is decided in the core
 * (INVARIANTS.md, "Refund"). **Nothing here sends money.** A refund is a payment request the
 * merchant signs in their own wallet; the core finds that payment on the ledger afterwards.
 *
 * What is this class's own:
 *
 * - **What the shop knows goes into a request from the shop, never from the caller:** the payment
 *   record, the order the refund is filed under (its entity id, as decimal text), the order's
 *   value (its grand total, the amount the quote was made for) and who asks (LD-0092).
 * - **A refund's id does not say which chain it is on.** The XRP Ledger and Xahau have a table
 *   each, so an id is looked up in both.
 * - **Every look at the ledger ends in took()** (LD-0092, LD-0098): the core hands a finding out
 *   once, and a result that is dropped is a finding nobody is told about.
 * - **A destination somebody entered is made known** where the refund is created (LD-0050).
 * - **The receiving account is read before a refund is created** (LD-0096): the core counts what
 *   the transaction table holds, and a payment that is on the ledger before the refund has to be
 *   stored before it, or it would be taken for a payment after the refund.
 * - **The cron looks after refunds first** (LD-0054, LD-0096): every followed-up paying account
 *   and every execution waiting for its booking, then the orders whose refund is followed up, so
 *   their receiving accounts are synced before the core looks for payments after the refund.
 */
class RefundFacade
{
    /**
     * Pages of 200 of the paying account's transactions a request reads at most: somebody waits
     * for the answer. A look that ends there is incomplete and says so; the next one reads on.
     */
    private const INTERACTIVE_MAX_PAGES = 5;

    /**
     * A transaction's `date` counts seconds from 2000-01-01; Unix time counts from 1970
     */
    private const LEDGER_EPOCH_OFFSET = 946684800;

    /**
     * Seconds creating a refund waits for its order's settlement lock
     */
    private const ORDER_LOCK_SECONDS = 30;

    /**
     * @var RefundServices
     */
    private RefundServices $refundServices;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

    /**
     * @var RefundNotifier
     */
    private RefundNotifier $notifier;

    /**
     * @var Explorer
     */
    private Explorer $explorer;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var RefundBooking
     */
    private RefundBooking $booking;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @param RefundServices $refundServices
     * @param OrderPaymentService $orderPayments
     * @param RefundNotifier $notifier
     * @param Explorer $explorer
     * @param LoggerInterface $logger
     * @param RefundBooking $booking
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        RefundServices $refundServices,
        OrderPaymentService $orderPayments,
        RefundNotifier $notifier,
        Explorer $explorer,
        LoggerInterface $logger,
        RefundBooking $booking,
        LockManagerInterface $lockManager
    ) {
        $this->refundServices = $refundServices;
        $this->orderPayments = $orderPayments;
        $this->notifier = $notifier;
        $this->explorer = $explorer;
        $this->logger = $logger;
        $this->booking = $booking;
        $this->lockManager = $lockManager;
    }

    /**
     * Whether payments on this chain can be refunded: the XRP Ledger and Xahau, not Stellar
     *
     * @param string $chain
     * @return bool
     */
    public function hasRefunds(string $chain): bool
    {
        return in_array($chain, [ChainCatalog::XRPL, ChainCatalog::XAHAU], true);
    }

    /**
     * What the order's payment record received, one payment at a time, from the local tables alone
     *
     * Every payment of the record's network on its account and tag is listed, also one in another
     * asset: the merchant has to see what a customer sent by mistake. Left out is what delivered
     * nothing (a failed transaction, a zero), as the core leaves it out.
     *
     * Each payment says what of it can still go back and lists its refunds, each refund as the
     * routes answer one, `{refund, paymentUri}`; the order says what was refunded so far. That is
     * read from the refund table, again without asking a node: opening an order is no look at the
     * ledger (LD-0054). A refund table that cannot be read does not take the payments with it:
     * the answer says `refundsUnreadable`, and `refunds` is null.
     *
     * @param PaymentIntent $intent the order's payment record, on a chain with refunds
     * @return array<string, mixed>
     */
    public function payments(PaymentIntent $intent): array
    {
        $overview = null;
        $unreadable = false;

        try {
            $overview = $this->service($intent->chain)->overview($intent);
        } catch (Throwable $error) {
            $unreadable = true;
            $this->logger->error('LedgerDirect: the refunds of an order could not be read', [
                'chain' => $intent->chain,
                'destination_account' => $intent->destinationAccount,
                'destination_tag' => $intent->destinationTag,
                'exception' => $error->getMessage(),
            ]);
        }

        return [
            'chain' => $intent->chain,
            'network' => $intent->network,
            'asset' => $intent->baseAsset,
            'amountRequested' => $intent->amountRequestedValue(),
            'issuer' => is_array($intent->amountRequested)
                ? (string) ($intent->amountRequested['issuer'] ?? '')
                : null,
            // What an amount in the shop's currency is typed in when a refund is asked for.
            'quoteCurrency' => $intent->quoteCurrency,
            // What a transaction's hash is appended to for a link; '' where there is no explorer.
            'explorerBase' => $this->explorer->transactionBase($intent->chain, $intent->network),
            'refundsUnreadable' => $unreadable,
            'refunds' => $overview === null ? null : [
                'received' => $overview->received,
                'credited' => $overview->credited,
                'surplus' => $overview->surplus,
                'surplusReturnable' => $overview->surplusReturnable,
                'orderRefunded' => $overview->orderRefunded,
                'orderRefundState' => $overview->orderRefundState,
            ],
            'payments' => $this->received($intent, $overview),
        ];
    }

    /**
     * A throttled sync of the order's receiving account (the list's "Refresh")
     *
     * SYNC_DONE, SYNC_THROTTLED or SYNC_FAILED of OrderPaymentService. It fetches what the ledger
     * has and decides nothing about the order: a payment it stores settles a waiting order with the
     * next run of the scheduled task.
     *
     * @param PaymentIntent $intent
     * @return string
     */
    public function refresh(PaymentIntent $intent): string
    {
        return $this->orderPayments->syncAccount(
            $intent->chain,
            $intent->destinationAccount,
            $intent->network,
            true
        );
    }

    /**
     * The core's request for what a user typed
     *
     * @param OrderInterface $order the order the refund is filed under
     * @param PaymentIntent $intent its payment record
     * @param string $createdBy the login name of the admin user who asks
     * @param array $typed sourceHash, purpose, amount, fiatAmount, everything, destination,
     *     destinationTag, destinationTagRepeat, ownWalletConfirmed and reason, as typed: amounts and
     *     tags stay text, the core reads them
     * @return RefundRequest
     */
    public function request(
        OrderInterface $order,
        PaymentIntent $intent,
        string $createdBy,
        array $typed
    ): RefundRequest {
        return new RefundRequest(
            intent: $intent,
            platformReference: (string) (int) $order->getEntityId(),
            sourceHash: (string) $typed['sourceHash'],
            purpose: (string) $typed['purpose'],
            amount: $typed['amount'] ?? null,
            fiatAmount: $typed['fiatAmount'] ?? null,
            // What the quote was made for: the total due before the invoice, the grand total.
            orderValue: (string) $order->getGrandTotal(),
            everything: ($typed['everything'] ?? false) === true,
            destination: $typed['destination'] ?? null,
            destinationTag: $typed['destinationTag'] ?? null,
            destinationTagRepeat: $typed['destinationTagRepeat'] ?? null,
            ownWalletConfirmed: ($typed['ownWalletConfirmed'] ?? false) === true,
            reason: $typed['reason'] ?? null,
            createdBy: $createdBy,
        );
    }

    /**
     * What the request would do; asks the ledger, stores nothing
     *
     * @param RefundRequest $request
     * @return RefundPreview
     */
    public function preview(RefundRequest $request): RefundPreview
    {
        return $this->service($request->intent->chain)->preview($request);
    }

    /**
     * Creates the refund, after an unthrottled sync of the receiving account of its payment
     *
     * A sync that fails is logged and the refund is created all the same: the next sync stores
     * what is missing, in the ledger it arrived in. One that goes to a destination a user entered
     * is made known to everybody who may edit orders.
     *
     * Stored under the order's settlement lock (LD-0095): a settlement asks whether a refund holds
     * the order and then invoices it, and a refund stored between the two would not hold it. The
     * lock is waited for; a settlement or booking holds it for moments. Still held after that, it
     * is logged and the refund is stored all the same.
     *
     * @param RefundRequest $request
     * @return Refund
     * @throws RefundRefusedException with the core's reasons
     */
    public function create(RefundRequest $request): Refund
    {
        $intent = $request->intent;

        $this->orderPayments->syncAccount($intent->chain, $intent->destinationAccount, $intent->network, false);

        $lock = OrderSettlementService::LOCK_PREFIX . $request->platformReference;
        $locked = $this->lockManager->lock($lock, self::ORDER_LOCK_SECONDS);

        if (!$locked) {
            $this->logger->warning('LedgerDirect: a refund is stored while its order\'s settlement lock is held', [
                'order' => $request->platformReference,
            ]);
        }

        try {
            $refund = $this->service($intent->chain)->create($request);
        } finally {
            if ($locked) {
                $this->lockManager->unlock($lock);
            }
        }

        $this->notifier->destinationEntered($refund);

        return $refund;
    }

    /**
     * The refund with this id, on whichever chain it is
     *
     * @param string $id 32 hex digits in lower case
     * @return Refund|null
     */
    public function find(string $id): ?Refund
    {
        foreach ([ChainCatalog::XRPL, ChainCatalog::XAHAU] as $chain) {
            $refund = $this->service($chain)->find($id);
            if ($refund !== null) {
                return $refund;
            }
        }

        return null;
    }

    /**
     * The refund after a look at the ledger, and what that look was: SYNC_DONE, SYNC_THROTTLED
     * (the paying account was read within the last seconds) or SYNC_FAILED (the ledger could not
     * be read to its end; the refund may have news that is not in the answer)
     *
     * Throttled per paying account and network, in a key space of its own: the payment sync of
     * the same account is neither held back by this nor counted as it. The refund is read again in
     * every case, also when the ledger is not asked.
     *
     * @param Refund $refund
     * @return array{0: Refund, 1: string}
     */
    public function look(Refund $refund): array
    {
        $throttle = $this->refundServices->throttle($refund->chain);

        if (!$throttle->shouldSync($refund->network, $refund->payingAccount)) {
            return [$this->current($refund), OrderPaymentService::SYNC_THROTTLED];
        }

        // Before the request, like the payment sync: a node that is down is not asked more often.
        $throttle->markSynced($refund->network, $refund->payingAccount);

        // A node that fails is in the result ("incomplete"), not an exception.
        $result = $this->refundServices->reconciler($refund->chain)
            ->reconcile($refund->payingAccount, $refund->network, self::INTERACTIVE_MAX_PAGES);

        $this->took($result);

        return [
            // What this look found executed took() has dealt with; it is not dealt with twice.
            $this->current($refund, $result->executed),
            $result->complete ? OrderPaymentService::SYNC_DONE : OrderPaymentService::SYNC_FAILED,
        ];
    }

    /**
     * Withdraws the refund, after the core has read the ledger once more
     *
     * What comes back can be cancelled, executed meanwhile, or still awaiting execution because
     * the ledger could not be read to its end.
     *
     * @param Refund $refund
     * @return RefundCancellation
     */
    public function cancel(Refund $refund): RefundCancellation
    {
        $cancellation = $this->service($refund->chain)->cancel($refund->id);

        if ($cancellation->reconciled !== null) {
            $this->took($cancellation->reconciled);
        }

        return $cancellation;
    }

    /**
     * The merchant names the transaction that paid the refund
     *
     * That executes it without a look at the paying account, so no result of a look will name it.
     *
     * @param Refund $refund
     * @param string $hash
     * @return Refund
     * @throws RefundRefusedException when it is not such a payment
     */
    public function attach(Refund $refund, string $hash): Refund
    {
        return $this->book($this->service($refund->chain)->attach($refund->id, $hash));
    }

    /**
     * The request the merchant signs; null for a refund that no longer awaits execution
     *
     * @param Refund $refund
     * @return string|null
     */
    public function paymentUri(Refund $refund): ?string
    {
        return $this->service($refund->chain)->paymentUri($refund);
    }

    /**
     * Where the result of every look at the ledger goes
     *
     * A finding is reported first, to the admin and the log: the core hands it out once, and a
     * result that arrives here is the only time. An execution is logged and goes to book(). A look
     * that did not reach the end of the ledger is logged as that, so "nothing found" is never read
     * as "nothing there"; so is a refund from before a reset of the test network, whose payment is
     * on no ledger any more.
     *
     * @param ReconcileResult $result
     * @return void
     */
    public function took(ReconcileResult $result): void
    {
        $this->report($result);

        foreach ($result->unreachable as $refund) {
            $this->logger->warning(
                'LedgerDirect: refund from before a reset of the test network, no payment for it can be found',
                [
                    'refund' => $refund->id,
                    'chain' => $refund->chain,
                    'network' => $refund->network,
                    'order' => $refund->platformReference,
                    'created_ledger' => $refund->createdLedger,
                ]
            );
        }

        foreach ($result->executed as $refund) {
            $this->book($refund);
        }
    }

    /**
     * The cron's look after refunds: every followed-up paying account, then every pending booking
     *
     * On each chain and network.
     * Open refunds are looked after on every run, closed ones hourly for seven days; the core keeps
     * that pace (RefundReconciler::GRACE_SECONDS, GRACE_INTERVAL_SECONDS). A look books nothing
     * itself: what it found executed waits for its booking with everything else, so one that failed
     * on an earlier run is tried again here. A refund from before a reset of the test network is
     * counted, not logged one by one: it stays until it is cancelled, and a line per refund every
     * run says nothing new. A network that fails is logged and counted; the others go on.
     *
     * @return array<string, int> accounts, incomplete, executed, findings, unreachable, booked, failed
     */
    public function lookAfterWatched(): array
    {
        $summary = ['accounts' => 0, 'incomplete' => 0, 'executed' => 0, 'findings' => 0, 'unreachable' => 0,
            'booked' => 0, 'failed' => 0];

        foreach ($this->refundServices->chains() as $chain) {
            foreach (ChainCatalog::chain($chain)->networks as $network) {
                try {
                    foreach ($this->refundServices->reconciler($chain)->reconcileWatched($network) as $result) {
                        $this->report($result);

                        ++$summary['accounts'];
                        $summary['incomplete'] += $result->complete ? 0 : 1;
                        $summary['executed'] += count($result->executed);
                        $summary['findings'] += count($result->findings);
                        $summary['unreachable'] += count($result->unreachable);
                    }
                } catch (Throwable $error) {
                    ++$summary['failed'];
                    $this->networkFailed('could not be looked after', $chain, $network, $error);
                }

                // Apart from the look: one that fails on an account keeps no booking back.
                try {
                    foreach ($this->service($chain)->awaitingBooking($network) as $refund) {
                        $summary['booked'] += $this->book($refund)->isBooked() ? 1 : 0;
                    }
                } catch (Throwable $error) {
                    ++$summary['failed'];
                    $this->networkFailed('could not be booked', $chain, $network, $error);
                }
            }
        }

        return $summary;
    }

    /**
     * Logs a pass over a network's refunds that failed; the next run tries again
     *
     * @param string $what what could not be done with them
     * @param string $chain
     * @param string $network
     * @param Throwable $error
     * @return void
     */
    private function networkFailed(string $what, string $chain, string $network, Throwable $error): void
    {
        $this->logger->error('LedgerDirect: the refunds of a network ' . $what, [
            'chain' => $chain,
            'network' => $network,
            'exception' => $error->getMessage(),
        ]);
    }

    /**
     * The orders with a refund of their money that is followed up, each with its payment record
     *
     * Open, or closed within the core's grace period, and not cancelled; a return is not followed
     * up for payments. In any state of the order, closed and canceled included: the cron syncs
     * their receiving accounts and then hands them to lookForPaymentsAfter(). A table that cannot be
     * read, an order that is gone and a payment record that cannot be read or is on another chain
     * are logged or left out; none keeps the others back.
     *
     * @return array<int, PaymentIntent> by the order's entity id
     */
    public function followedUpOrders(): array
    {
        $closedSince = time() - RefundReconciler::GRACE_SECONDS;
        $references = [];

        foreach ($this->refundServices->chains() as $chain) {
            foreach (ChainCatalog::chain($chain)->networks as $network) {
                try {
                    foreach ($this->followedUpReferences($chain, $network, $closedSince) as $reference) {
                        $references[$reference] = $chain;
                    }
                } catch (Throwable $error) {
                    $this->logger->error('LedgerDirect: refunds could not be read to look for payments after them', [
                        'chain' => $chain,
                        'network' => $network,
                        'exception' => $error->getMessage(),
                    ]);
                }
            }
        }

        $intents = [];

        foreach ($references as $reference => $chain) {
            if (preg_match('/^[1-9]\d{0,9}\z/', (string) $reference) !== 1) {
                continue;
            }

            try {
                $intent = $this->orderPayments->readPaymentIntent($this->orderPayments->getOrderById((int) $reference));
            } catch (Throwable $error) {
                $intent = null;
                $this->logger->warning('LedgerDirect: the payment record of an order with a refund could not be read', [
                    'order' => (string) $reference,
                    'exception' => $error->getMessage(),
                ]);
            }

            // A record on another chain than its refund's table is not this table's to ask about.
            if ($intent !== null && $intent->chain === $chain) {
                $intents[(int) $reference] = $intent;
            }
        }

        return $intents;
    }

    /**
     * What the orders with a followed-up refund of their money are filed under, on one network
     *
     * @param string $chain
     * @param string $network
     * @param int $closedSince
     * @return string[]
     */
    private function followedUpReferences(string $chain, string $network, int $closedSince): array
    {
        $table = $this->refundServices->repository($chain);
        $references = [];

        foreach ($table->watchedAccounts($network, $closedSince) as $account) {
            foreach ($table->findWatched($network, $account, $closedSince) as $refund) {
                if ($refund->purpose === Refund::PURPOSE_ORDER_REFUND && !$refund->isCancelled()) {
                    $references[] = $refund->platformReference;
                }
            }
        }

        return $references;
    }

    /**
     * Asks the core for payments that arrived after an order's refund (LD-0096) and tells each one
     *
     * Run after the receiving accounts are synced: the core counts what the table holds.
     *
     * @param array $orders PaymentIntent by the order's entity id, as followedUpOrders() returns them
     * @return int the changes told
     */
    public function lookForPaymentsAfter(array $orders): int
    {
        $told = 0;

        foreach ($orders as $orderId => $intent) {
            try {
                $changes = $this->service($intent->chain)->lookForPaymentsAfter($intent, (string) $orderId);
            } catch (Throwable $error) {
                $this->logger->error('LedgerDirect: could not look for payments after the refund of an order', [
                    'order' => (string) $orderId,
                    'exception' => $error->getMessage(),
                ]);

                continue;
            }

            foreach ($changes as $change) {
                $this->tell($change);
                ++$told;
            }
        }

        return $told;
    }

    /**
     * Findings to the admin and the log, executions and an unfinished look to the log; books nothing
     *
     * @param ReconcileResult $result
     * @return void
     */
    private function report(ReconcileResult $result): void
    {
        foreach ($result->findings as $change) {
            $this->tell($change);
        }

        foreach ($result->executed as $refund) {
            $this->logger->info('LedgerDirect: refund found executed on the ledger', [
                'refund' => $refund->id,
                'chain' => $refund->chain,
                'network' => $refund->network,
                'order' => $refund->platformReference,
                'hash' => $refund->executedHash,
                'matched_by' => $refund->matchedBy,
            ]);
        }

        if (!$result->complete) {
            $this->logger->warning('LedgerDirect: the paying account could not be read to the end', [
                'account' => $result->account,
                'network' => $result->network,
                'reason' => $result->error,
            ]);
        }
    }

    /**
     * A finding to the admin and the log; a change without one tells nothing
     *
     * @param RefundChange $change
     * @return void
     */
    private function tell(RefundChange $change): void
    {
        if ($change->finding !== null) {
            $this->notifier->finding($change->after, $change->finding);
        }
    }

    /**
     * Where an executed refund is booked on its order (LD-0094): once, through the core's claim
     *
     * This is the one place the booking goes; took(), look(), attach() and the cron pass every
     * execution here (RefundBooking).
     *
     * @param Refund $refund
     * @return Refund the refund as it is afterwards
     */
    private function book(Refund $refund): Refund
    {
        return $this->booking->book($refund);
    }

    /**
     * The refund as it is stored now, passed to book() if it is executed and not booked yet
     *
     * @param Refund $refund
     * @param Refund[] $tried refunds took() passed to book() a moment ago
     * @return Refund
     */
    private function current(Refund $refund, array $tried = []): Refund
    {
        $now = $this->service($refund->chain)->find($refund->id) ?? $refund;

        if (!$now->isExecuted() || $now->isBooked()) {
            return $now;
        }

        foreach ($tried as $other) {
            if ($other->id === $now->id) {
                return $now;
            }
        }

        return $this->book($now);
    }

    /**
     * The payments of the record's network on its account and tag, each with its refunds
     *
     * @param PaymentIntent $intent
     * @param PaymentOverview|null $overview null when the refund table could not be read
     * @return array<int, array<string, mixed>>
     */
    private function received(PaymentIntent $intent, ?PaymentOverview $overview): array
    {
        $requested = is_array($intent->amountRequested)
            ? LedgerAmount::issued(
                (string) $intent->amountRequested['currency'],
                (string) $intent->amountRequested['issuer'],
                $intent->amountRequestedValue()
            )
            : LedgerAmount::native($intent->amountRequestedValue());
        $transactions = $this->refundServices->transactions($intent->chain)
            ->findTransactions($intent->destinationAccount, $intent->destinationTag);

        $rows = [];
        foreach ($transactions as $transaction) {
            $delivered = $transaction->network === $intent->network ? $this->delivered($transaction->meta) : null;
            // A zero is no payment (INVARIANTS.md, "Settlement"): nothing to list, nothing to return.
            if ($delivered === null || BigDecimal::of($delivered->value)->isZero()) {
                continue;
            }

            $payment = $overview?->find($transaction->hash);
            $rows[] = [
                'id' => $transaction->hash,
                'sender' => $transaction->account,
                'amount' => [
                    'value' => $delivered->value,
                    'asset' => $delivered->isNative()
                        ? ChainCatalog::chain($intent->chain)->nativeAsset
                        : $this->currencyName((string) $delivered->currency),
                    'issuer' => $delivered->issuer,
                ],
                'quotedAsset' => $delivered->sameAsset($requested),
                'hash' => $transaction->hash,
                'ledgerIndex' => (int) $transaction->ledgerIndex,
                'date' => gmdate('c', $transaction->date + self::LEDGER_EPOCH_OFFSET),
                'explorerUrl' => $this->explorer->transactionUrl($intent->chain, $intent->network, $transaction->hash),
                // Null where there is nothing to say: no readable refund table, or a payment the
                // core does not count.
                'refunds' => $payment === null ? null : [
                    'refunded' => $payment->refunded,
                    'pending' => $payment->pending,
                    'refundable' => $payment->refundable,
                    'limits' => $payment->limits,
                    'requests' => array_map(fn (Refund $refund): array => [
                        'refund' => $refund->toArray(),
                        'paymentUri' => $this->paymentUri($refund),
                    ], $payment->refunds),
                ],
            ];
        }

        return $rows;
    }

    /**
     * What a stored transaction delivered, as the core reads it
     *
     * Null for a failed one or one whose amount cannot be read.
     *
     * @param array $meta
     * @return LedgerAmount|null
     */
    private function delivered(array $meta): ?LedgerAmount
    {
        $result = $meta['TransactionResult'] ?? LedgerTransaction::RESULT_SUCCESS;
        $wire = $meta['delivered_amount'] ?? $meta['DeliveredAmount'] ?? null;

        if ($result !== LedgerTransaction::RESULT_SUCCESS || $wire === null) {
            return null;
        }

        try {
            return LedgerAmount::fromWire($wire);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
    }

    /**
     * An XRPL currency code as a name: the 40-hex form decodes to its ASCII letters, anything else stays
     *
     * @param string $currency
     * @return string
     */
    private function currencyName(string $currency): string
    {
        if (preg_match('/^[0-9A-F]{40}$/i', $currency)) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $decoded = rtrim((string) hex2bin($currency), "\0");

            if ($decoded !== '' && preg_match('/^[A-Za-z0-9]+$/', $decoded)) {
                return $decoded;
            }
        }

        return $currency;
    }

    /**
     * The refund service of a chain with refunds
     *
     * @param string $chain
     * @return RefundService
     */
    private function service(string $chain): RefundService
    {
        if (!$this->hasRefunds($chain)) {
            throw new InvalidArgumentException(sprintf('There are no refunds on chain "%s".', $chain));
        }

        return $this->refundServices->service($chain);
    }
}
