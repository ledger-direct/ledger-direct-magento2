<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Cron;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Cron\SettlePendingOrders;
use Hardcastle\LedgerDirect\Helper\SystemConfig;
use Hardcastle\LedgerDirect\Model\Settlement\SettlementResult;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\OrderSettlementService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use InvalidArgumentException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Hardcastle\LedgerDirect\Model\PaymentMethods;

class SettlePendingOrdersTest extends TestCase
{
    /** @var OrderPaymentService|MockObject */
    private $orderPaymentService;

    /** @var OrderSettlementService|MockObject */
    private $settlementService;

    /** @var LoggerInterface|MockObject */
    private $logger;

    private SettlePendingOrders $cron;

    /** @var SystemConfig|MockObject */
    private $systemConfig;

    /** @var array<string, string> The configured receiving account by chain; a missing chain has none. */
    private array $configuredAccounts = [];

    /** @var Order[] */
    private array $pendingOrders = [];

    /** @var array<int, PaymentIntent|null|\Throwable> keyed by spl_object_id of the order */
    private array $intents = [];

    /** @var RefundFacade|MockObject */
    private $refunds;

    /** @var string[] what the run did, in order */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->orderPaymentService = $this->createMock(OrderPaymentService::class);
        $this->settlementService = $this->createMock(OrderSettlementService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $collection = $this->createMock(Collection::class);
        $collection->method('join')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturnCallback(fn () => new \ArrayIterator($this->pendingOrders));
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(function () use ($collection) {
            $this->calls[] = 'load open orders';

            return $collection;
        });
        $this->refunds = $this->createMock(RefundFacade::class);

        $this->orderPaymentService->method('readPaymentIntent')->willReturnCallback(function (Order $order) {
            $intent = $this->intents[spl_object_id($order)] ?? null;
            if ($intent instanceof \Throwable) {
                throw $intent;
            }

            return $intent;
        });

        $this->systemConfig = $this->createMock(SystemConfig::class);
        $this->systemConfig->method('getDestinationAccount')
            ->willReturnCallback(fn (string $chain) => $this->configuredAccounts[$chain] ?? '');
        $this->systemConfig->method('getNetwork')->willReturn('testnet');

        $this->cron = new SettlePendingOrders(
            $collectionFactory,
            $this->orderPaymentService,
            $this->settlementService,
            $this->logger,
            $this->systemConfig,
            new PaymentMethods(),
            $this->refunds
        );
    }

    /**
     * Plan §11: refunds first, the open orders loaded after the bookings, the payments after a
     * refund looked for in what the sync stored, the orders settled last
     */
    public function testRefundsComeFirstAndPaymentsAfterARefundAreLookedForAfterTheSync(): void
    {
        $order = $this->givenPendingOrder($this->intent());
        $record = fn (string $call) => function () use ($call) {
            $this->calls[] = $call;

            return match ($call) {
                'look after refunds' => [],
                'followed-up orders' => [42 => $this->intent('rRefunded')],
                'payments after refund' => 1,
                default => null,
            };
        };
        $this->refunds->method('lookAfterWatched')->willReturnCallback($record('look after refunds'));
        $this->refunds->method('followedUpOrders')->willReturnCallback($record('followed-up orders'));
        $this->refunds->expects($this->once())->method('lookForPaymentsAfter')->with([42 => $this->intent('rRefunded')])
            ->willReturnCallback($record('payments after refund'));
        $this->orderPaymentService->method('syncLedger')->willReturnCallback($record('sync'));
        $this->orderPaymentService->method('matchOrder')->with($order)->willReturnCallback($record('match'));

        $this->cron->execute();

        $this->assertSame(
            ['look after refunds', 'followed-up orders', 'load open orders', 'sync', 'sync', 'payments after refund', 'match'],
            $this->calls
        );
    }

    /**
     * A refund that cannot be looked after keeps no order from settling
     */
    public function testAFailingRefundPhaseLetsTheOthersRun(): void
    {
        $this->givenPendingOrder($this->intent());
        $this->refunds->method('lookAfterWatched')->willThrowException(new \RuntimeException('node down'));
        $this->refunds->method('followedUpOrders')->willThrowException(new \RuntimeException('table gone'));
        $this->refunds->method('lookForPaymentsAfter')->willThrowException(new \RuntimeException('table gone'));
        $this->orderPaymentService->method('matchOrder')->willReturn($this->intent());
        $this->settlementService->expects($this->once())->method('settle')
            ->willReturn(new SettlementResult(SettlementResult::SETTLED, '1', '1'));
        $this->logger->expects($this->exactly(3))->method('error');
        $context = [];
        $this->logger->method('info')->willReturnCallback(function (string $message, array $c) use (&$context): void {
            $context = $c;
        });

        $this->cron->execute();

        $this->assertSame(1, $context['settled']);
        $this->assertSame(3, $context['refunds']['failed']);
    }

    /**
     * A payment after the refund arrives on a closed or canceled order as well: the receiving
     * account of every followed-up order is synced, whatever the order's state
     */
    public function testTheAccountsOfFollowedUpOrdersAreSyncedWhateverTheirState(): void
    {
        $this->refunds->method('followedUpOrders')->willReturn([42 => $this->intent('rClosedOrder', 'mainnet')]);
        $this->orderPaymentService->expects($this->once())->method('syncLedger')
            ->with('XRPL', 'rClosedOrder', 'mainnet', false);

        $this->cron->execute();
    }

    /**
     * The harness reads this line (safetyNet()): the name and the old keys stay, refunds is added
     * with the counts Shopware's task logs
     */
    public function testTheLogLineKeepsItsNameAndKeysAndCarriesTheRefunds(): void
    {
        $summary = ['accounts' => 2, 'incomplete' => 0, 'executed' => 1, 'findings' => 0, 'unreachable' => 3,
            'booked' => 1, 'failed' => 0];
        $this->refunds->method('lookAfterWatched')->willReturn($summary);
        $this->refunds->method('lookForPaymentsAfter')->willReturn(0);
        $this->logger->expects($this->once())->method('info')->with('LedgerDirect: scheduled settlement run', [
            'accounts_synced' => 0,
            'checked' => 0,
            'settled' => 0,
            'refunds' => $summary + ['payments_after_refund' => 0],
        ]);

        $this->cron->execute();
    }

    /**
     * Two orders on one receiving account cost one node request, not two; a third on the
     * other network costs a second. Every order is then matched against the local table.
     */
    public function testTheLedgerIsSyncedOncePerReceivingAccountAndNetwork(): void
    {
        $first = $this->givenPendingOrder($this->intent('rMerchant', 'testnet'));
        $second = $this->givenPendingOrder($this->intent('rMerchant', 'testnet'));
        $third = $this->givenPendingOrder($this->intent('rMerchant', 'mainnet'));

        $synced = [];
        $this->orderPaymentService->expects($this->exactly(2))->method('syncLedger')
            ->willReturnCallback(function (string $chain, string $account, string $network, bool $throttled) use (&$synced): void {
                $synced[] = [$chain, $account, $network, $throttled];
            });
        $matched = [];
        $this->orderPaymentService->expects($this->exactly(3))->method('matchOrder')
            ->willReturnCallback(function (Order $order) use (&$matched) {
                $matched[] = $order;

                return null;
            });
        $this->settlementService->expects($this->never())->method('settle');

        $this->cron->execute();

        $this->assertSame(
            [['XRPL', 'rMerchant', 'testnet', false], ['XRPL', 'rMerchant', 'mainnet', false]],
            $synced,
            'unthrottled, once per chain, account and network'
        );
        $this->assertSame([$first, $second, $third], $matched);
    }

    /**
     * A payment on an order the merchant cancelled, with nothing else pending, must still reach
     * the transaction table: the configured account is synced on every run, whether or not an
     * order points at it.
     */
    public function testTheConfiguredAccountIsSyncedEvenWithNothingPending(): void
    {
        $this->configuredAccounts = ['XRPL' => 'rConfiguredAccount'];

        $this->orderPaymentService->expects($this->once())->method('syncLedger')
            ->with('XRPL', 'rConfiguredAccount', 'testnet', false);
        $this->orderPaymentService->expects($this->never())->method('matchOrder');

        $this->cron->execute();
    }

    /**
     * Every chain's configured account is synced on its own chain: the same address may receive
     * on the XRP Ledger and on Xahau, and the two are different accounts in different tables.
     */
    public function testEveryChainsConfiguredAccountIsSyncedOnItsChain(): void
    {
        $this->configuredAccounts = ['XRPL' => 'rSameAddress', 'XAHAU' => 'rSameAddress'];
        $xahauOrder = $this->givenPendingOrder(
            PaymentIntent::quote('xahau-xah-payment', 'XAHAU', 'testnet', 'XAH', 'USD', 'XAH/USD', 1.0, 1.0, 'rSameAddress', 1)
        );

        $synced = [];
        $this->orderPaymentService->expects($this->exactly(2))->method('syncLedger')
            ->willReturnCallback(function (string $chain, string $account, string $network, bool $throttled) use (&$synced): void {
                $synced[] = [$chain, $account, $network];
            });
        $this->orderPaymentService->expects($this->once())->method('matchOrder')->with($xahauOrder)->willReturn(null);

        $this->cron->execute();

        $this->assertSame([['XRPL', 'rSameAddress', 'testnet'], ['XAHAU', 'rSameAddress', 'testnet']], $synced);
    }

    public function testSettlesEveryPendingOrderWhosePaymentArrived(): void
    {
        $paid = $this->givenPendingOrder($this->intent());
        $unpaid = $this->givenPendingOrder($this->intent());
        $fulfilled = $this->intent()->withFulfillment('HASH', 1.0);

        $this->orderPaymentService->method('matchOrder')
            ->willReturnCallback(fn (Order $order) => $order === $paid ? $fulfilled : null);
        $this->settlementService->expects($this->once())->method('settle')->with($paid, $fulfilled)
            ->willReturn(new SettlementResult(SettlementResult::SETTLED, '1', '1'));
        $this->logger->expects($this->once())->method('info')
            ->with($this->anything(), $this->callback(static fn (array $context): bool => array_slice($context, 0, 3)
                === ['accounts_synced' => 1, 'checked' => 2, 'settled' => 1]));

        $this->cron->execute();
    }

    /**
     * An order from before the core retrofit ("Missing schema_version"), or one never quoted,
     * is skipped with a log line and must not stop the run.
     */
    public function testAnUnreadableOrNeverQuotedOrderIsSkipped(): void
    {
        $this->givenPendingOrder(new InvalidArgumentException('Missing schema_version'));
        $this->givenPendingOrder(null);
        $fine = $this->givenPendingOrder($this->intent());

        $this->logger->expects($this->once())->method('error');
        $this->orderPaymentService->expects($this->once())->method('syncLedger');
        $this->orderPaymentService->expects($this->once())->method('matchOrder')->with($fine)->willReturn(null);

        $this->cron->execute();
    }

    /**
     * One broken order must not stop the others from being settled.
     */
    public function testAFailingOrderIsLoggedAndTheRestContinues(): void
    {
        $broken = $this->givenPendingOrder($this->intent());
        $fine = $this->givenPendingOrder($this->intent());

        $this->orderPaymentService->method('matchOrder')
            ->willReturnCallback(function (Order $order) use ($broken) {
                if ($order === $broken) {
                    throw new \RuntimeException('boom');
                }

                return null;
            });
        $this->logger->expects($this->once())->method('error');

        $this->cron->execute();

        $this->assertNotNull($fine);
    }

    public function testAnAccountWhoseSyncBreaksLetsTheOthersAndTheSettlementRun(): void
    {
        $this->givenPendingOrder($this->intent('rBroken', 'testnet'));
        $fine = $this->givenPendingOrder($this->intent('rMerchant', 'testnet'));

        $synced = [];
        $this->orderPaymentService->method('syncLedger')
            ->willReturnCallback(function (string $chain, string $account) use (&$synced): void {
                if ($account === 'rBroken') {
                    throw new \TypeError('not an Exception');
                }
                $synced[] = $account;
            });
        $matched = [];
        $this->orderPaymentService->method('matchOrder')->willReturnCallback(function (Order $order) use (&$matched) {
            $matched[] = $order;

            return null;
        });
        $this->logger->expects($this->once())->method('error')
            ->with('LedgerDirect: ledger sync failed, matching against stored transactions', $this->callback(
                static fn (array $context): bool => $context['destination_account'] === 'rBroken'
            ));
        $logged = [];
        $this->logger->method('info')->willReturnCallback(function (string $message) use (&$logged): void {
            $logged[] = $message;
        });

        $this->cron->execute();

        $this->assertSame(['rMerchant'], $synced);
        $this->assertCount(2, $matched, 'both orders match against what is stored');
        $this->assertContains($fine, $matched);
        $this->assertContains('LedgerDirect: scheduled settlement run', $logged);
    }

    /**
     * @param PaymentIntent|\Throwable|null $intent what readPaymentIntent() returns or throws
     */
    private function givenPendingOrder(PaymentIntent|\Throwable|null $intent): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn((string) (100 + count($this->pendingOrders)));
        $this->pendingOrders[] = $order;
        $this->intents[spl_object_id($order)] = $intent;

        return $order;
    }

    private function intent(string $account = 'rMerchant', string $network = 'testnet'): PaymentIntent
    {
        return PaymentIntent::quote('xrp-payment', 'XRPL', $network, 'XRP', 'USD', 'XRP/USD', 1.0, 1.0, $account, 1);
    }
}
