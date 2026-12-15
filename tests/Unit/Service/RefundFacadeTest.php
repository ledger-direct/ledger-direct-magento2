<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The facade against the core's own refund services, with tables in memory and a node stub
 */
class RefundFacadeTest extends TestCase
{
    use Refunds;

    private const TAG = 31337;

    /** @var array<string, InMemoryXrplTransactionRepository> */
    private array $payments = [];

    /** @var array<string, RefundRepositoryInterface> */
    private array $refunds = [];

    private StubHttpClient $http;

    private RecordingLogger $logger;

    /** @var array<int, array{0: string, 1: string, 2?: string}> what the notifier was told */
    private array $told = [];

    /** @var array<int, array{0: string, 1: string, 2: string, 3: bool}> */
    private array $syncs = [];

    /** @var string[] the refunds handed to the booking, by id */
    private array $booked = [];

    /** @var array<int, PaymentIntent> the payment record of each order the facade may read */
    private array $orders = [];

    /** @var string[] the order lock taken and let go, with the node requests made by then */
    private array $locks = [];

    private bool $lockFree = true;

    protected function setUp(): void
    {
        foreach (['XRPL', 'XAHAU'] as $chain) {
            $this->payments[$chain] = new InMemoryXrplTransactionRepository();
            $this->refunds[$chain] = new InMemoryRefundRepository($chain);
        }
        $this->http = new StubHttpClient();
        $this->logger = new RecordingLogger();
    }

    public function testRefundsExistOnTheXrpLedgerAndXahauOnly(): void
    {
        $facade = $this->facade();

        $this->assertTrue($facade->hasRefunds('XRPL'));
        $this->assertTrue($facade->hasRefunds('XAHAU'));
        $this->assertFalse($facade->hasRefunds('STELLAR'));
    }

    /**
     * The order the refund is filed under, the value its quote was made for and who asks come
     * from the shop; what was typed is passed on as typed
     */
    public function testARequestTakesWhatTheShopKnowsFromTheShop(): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn('42');
        $order->method('getGrandTotal')->willReturn('12.5000');

        $request = $this->facade()->request($order, self::intent(), 'm.jansen', [
            'sourceHash' => str_repeat('A', 64),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '0.10',
            'fiatAmount' => null,
            'everything' => false,
            'destination' => self::$customer,
            'destinationTag' => '007',
            'destinationTagRepeat' => '007',
            'ownWalletConfirmed' => true,
            'reason' => 'Damaged',
        ]);

        $this->assertSame('42', $request->platformReference);
        $this->assertSame('12.5000', $request->orderValue);
        $this->assertSame('m.jansen', $request->createdBy);
        $this->assertSame(['0.10', '007', '007', true], [
            $request->amount,
            $request->destinationTag,
            $request->destinationTagRepeat,
            $request->ownWalletConfirmed,
        ]);
    }

    /**
     * The core hands a finding out once; took() tells each one, once, and logs what else a look
     * found, so "nothing found" is never read as "nothing there"
     */
    public function testTookTellsEachFindingOnceAndLogsTheRest(): void
    {
        $refund = self::aRefund(1);
        $finding = self::aFinding(RefundFinding::AMOUNT_MISMATCH);
        $executed = self::aRefund(2)->executed(
            str_repeat('C', 64),
            22_475_200,
            1_800_000_200,
            self::$merchant,
            LedgerAmount::native('1.5'),
            Refund::MATCHED_BY_REFERENCE,
            1_800_000_200
        );

        $this->facade()->took(new ReconcileResult(
            account: self::$merchant,
            network: 'testnet',
            complete: false,
            error: 'timeout',
            executed: [$executed],
            findings: [
                new RefundChange($refund, $refund->withFinding($finding), $finding),
                new RefundChange($executed, $executed),
            ],
            unreachable: [self::aRefund(3)],
        ));

        $this->assertSame([['finding', $refund->id, RefundFinding::AMOUNT_MISMATCH]], $this->told);
        $this->assertSame([
            'LedgerDirect: refund found executed on the ledger',
            'LedgerDirect: the paying account could not be read to the end',
            'LedgerDirect: refund from before a reset of the test network, no payment for it can be found',
        ], array_column($this->logger->records(), 'message'));
        $this->assertSame([$executed->id], $this->booked, 'the execution goes to its booking');
    }

    /**
     * A look reads the paying account once per interval; the refund is read again either way
     */
    public function testALookIsThrottledPerPayingAccount(): void
    {
        $refund = self::aRefund(1);
        $this->refunds['XRPL']->insert($refund);
        $facade = $this->facade();

        [$first, $sync] = $facade->look($refund);
        $asked = count($this->http->requestedUris);
        [$second, $again] = $facade->look($refund);

        $this->assertSame([OrderPaymentService::SYNC_DONE, OrderPaymentService::SYNC_THROTTLED], [$sync, $again]);
        $this->assertGreaterThan(0, $asked);
        $this->assertCount($asked, $this->http->requestedUris, 'the second look asks no node');
        $this->assertEquals($refund, $first);
        $this->assertEquals($refund, $second);
    }

    public function testALookThatCannotReadTheLedgerSaysSo(): void
    {
        $refund = self::aRefund(1);
        $this->refunds['XRPL']->insert($refund);
        $this->http = new StubHttpClient(2.5, [], 503);

        [, $sync] = $this->facade()->look($refund);

        $this->assertSame(OrderPaymentService::SYNC_FAILED, $sync);
        $this->assertContains(
            'LedgerDirect: the paying account could not be read to the end',
            array_column($this->logger->records(), 'message')
        );
    }

    /**
     * The receiving account is read before a refund is created, unthrottled, and a sync that
     * fails does not stop it (LD-0096); a refusal is the core's and tells nobody anything
     */
    public function testCreatingReadsTheReceivingAccountFirst(): void
    {
        $facade = $this->facade();
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn('42');
        $order->method('getGrandTotal')->willReturn('12.5');
        $request = $facade->request($order, self::intent(), 'admin', [
            'sourceHash' => str_repeat('A', 64),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '1',
        ]);

        try {
            $facade->create($request);
            $this->fail('A refund of a payment that is not stored is refused.');
        } catch (RefundRefusedException $refused) {
            $this->assertTrue($refused->has('source_not_found'));
        }

        $this->assertSame([['XRPL', self::$merchant, 'testnet', false]], $this->syncs);
        $this->assertSame([], $this->told);
    }

    /**
     * LD-0095: a settlement asks whether a refund holds the order and then invoices it; a refund
     * stored between the two would not hold it. The core asks the node while it creates, so the
     * requests made between taking the lock and letting it go show where it ran; a refusal lets
     * the lock go too.
     */
    public function testARefundIsCreatedUnderItsOrdersSettlementLock(): void
    {
        $this->paid('A', '1500000');
        $this->http = new StubHttpClient(2.5, [], 503);

        try {
            $this->facade()->create($this->orderRefundRequest());
            $this->fail('With the node down the refund is refused.');
        } catch (RefundRefusedException $refused) {
            $this->assertTrue($refused->has('ledger_unavailable'));
        }

        $this->assertCount(2, $this->locks);
        $this->assertSame('lock ledger_direct_settle_42 30, 0 asked', $this->locks[0]);
        $this->assertMatchesRegularExpression('/^unlock ledger_direct_settle_42, [1-9]\d* asked$/', $this->locks[1]);
    }

    public function testALockStillHeldAfterTheWaitIsLoggedAndTheRefundCreatedAllTheSame(): void
    {
        $this->paid('A', '1500000');
        $this->http = new StubHttpClient(2.5, [], 503);
        $this->lockFree = false;

        try {
            $this->facade()->create($this->orderRefundRequest());
            $this->fail('With the node down the refund is refused, after the core was asked to create it.');
        } catch (RefundRefusedException $refused) {
            $this->assertTrue($refused->has('ledger_unavailable'), 'the core was asked');
        }

        $this->assertSame(['lock ledger_direct_settle_42 30, 0 asked'], $this->locks, 'nothing to let go');
        $this->assertContains(
            'LedgerDirect: a refund is stored while its order\'s settlement lock is held',
            array_column($this->logger->records(), 'message')
        );
    }

    public function testARefundIsFoundOnEitherChainByItsExactId(): void
    {
        $refund = self::aRefund(10, 'XAHAU');
        $this->refunds['XAHAU']->insert($refund);
        $facade = $this->facade();

        $this->assertEquals($refund, $facade->find($refund->id));
        $this->assertNull($facade->find(strtoupper($refund->id)));
        $this->assertNull($facade->find(str_pad('b', 32, '0', STR_PAD_LEFT)));
    }

    /**
     * What arrived on the record's account, tag and network, from the local tables: a payment in
     * another asset is listed and marked, a failed transaction and a zero are not
     */
    public function testThePaymentsAreWhatArrivedEachWithItsRefunds(): void
    {
        $this->paid('A', '1500000');
        $this->paid('B', '1500000', network: 'mainnet');
        $this->paid('C', '1500000', result: 'tecPATH_DRY');
        $this->paid('D', '0');
        $this->paid('E', ['currency' => 'USD', 'issuer' => self::$customer, 'value' => '2']);
        $refund = self::aRefund(1);
        $this->refunds['XRPL']->insert($refund);

        $answer = $this->facade()->payments(self::intent());

        $this->assertSame([str_repeat('E', 64), str_repeat('A', 64)], array_column($answer['payments'], 'hash'));
        [$other, $quoted] = $answer['payments'];
        $this->assertSame(['value' => '2', 'asset' => 'USD', 'issuer' => self::$customer], $other['amount']);
        $this->assertFalse($other['quotedAsset']);
        $this->assertSame(['value' => '1.5', 'asset' => 'XRP', 'issuer' => null], $quoted['amount']);
        $this->assertTrue($quoted['quotedAsset']);
        $this->assertSame('https://testnet.xrpl.org/transactions/' . str_repeat('A', 64), $quoted['explorerUrl']);
        $this->assertSame([$refund->id], array_map(
            static fn (array $request): string => $request['refund']['id'],
            $quoted['refunds']['requests']
        ));
        $this->assertSame('1.5', $quoted['refunds']['pending']);
        $this->assertFalse($answer['refundsUnreadable']);
        $this->assertSame(['chain' => 'XRPL', 'network' => 'testnet', 'asset' => 'XRP'], array_slice($answer, 0, 3));
    }

    public function testARefundTableThatCannotBeReadDoesNotTakeThePaymentsWithIt(): void
    {
        $this->paid('A', '1500000');
        $broken = $this->createStub(RefundRepositoryInterface::class);
        $broken->method('findBySource')->willThrowException(new RuntimeException('Base table or view not found'));
        $this->refunds['XRPL'] = $broken;

        $answer = $this->facade()->payments(self::intent());

        $this->assertTrue($answer['refundsUnreadable']);
        $this->assertNull($answer['refunds']);
        $this->assertSame([str_repeat('A', 64)], array_column($answer['payments'], 'hash'));
        $this->assertNull($answer['payments'][0]['refunds']);
    }

    public function testRefreshingIsAThrottledSyncOfTheReceivingAccount(): void
    {
        $this->assertSame('synced', $this->facade()->refresh(self::intent()));
        $this->assertSame([['XRPL', self::$merchant, 'testnet', true]], $this->syncs);
    }

    /**
     * The cron's look (plan §11 step 1): every execution waiting for its booking is booked, on
     * each chain, and a chain whose table fails is counted and keeps the other from nothing
     */
    public function testTheCronBooksWhatAwaitsItsBookingOnEveryChain(): void
    {
        $this->refunds['XAHAU']->insert(self::executedRefund(self::aRefund(2, 'XAHAU')));
        $broken = $this->createStub(RefundRepositoryInterface::class);
        $broken->method('watchedAccounts')->willThrowException(new RuntimeException('table gone'));
        $this->refunds['XRPL'] = $broken;

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(['accounts', 'incomplete', 'executed', 'findings', 'unreachable', 'booked', 'failed'], array_keys($summary));
        $this->assertSame([self::aRefund(2, 'XAHAU')->id], $this->booked);
        $this->assertSame(1, $summary['booked']);
        $this->assertSame(4, $summary['failed'], 'the look and the bookings, on testnet and mainnet of the broken chain');
    }

    public function testALookThatFailsKeepsNoBookingBack(): void
    {
        $stranded = self::executedRefund(self::aRefund(3));
        $reads = 0;
        $table = $this->createStub(RefundRepositoryInterface::class);
        $table->method('watchedAccounts')->willReturnCallback(
            static fn (string $network): array => $network === 'testnet' ? [self::$merchant] : []
        );
        $table->method('findWatched')->willReturnCallback(function () use (&$reads, $stranded): array {
            if (++$reads === 1) {
                throw new RuntimeException('a row the look cannot read');
            }

            return [$stranded];
        });
        $this->refunds['XRPL'] = $table;

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame([$stranded->id], $this->booked);
        $this->assertSame(1, $summary['booked']);
        $this->assertSame(1, $summary['failed'], 'the look on testnet');
    }

    /**
     * Plan §11 step 2: orders whose refund of their money is followed up, closed ones included;
     * returns, cancelled refunds, orders that are gone and records on another chain are not
     */
    public function testTheFollowedUpOrdersAreThoseWithARefundOfTheirMoney(): void
    {
        foreach ([
            self::aRefund(1, platformReference: '42'),
            self::executedRefund(self::aRefund(2, platformReference: '43')),
            self::aRefund(3, platformReference: '44')->cancelled(time()),
            Refund::fromRow(['purpose' => Refund::PURPOSE_SURPLUS_RETURN]
                + self::executedRefund(self::aRefund(4, platformReference: '45'))->toRow(), 'XRPL'),
            self::executedRefund(self::aRefund(5, platformReference: '46')),
            self::executedRefund(self::aRefund(6, platformReference: '47')),
        ] as $refund) {
            $this->assertTrue($this->refunds['XRPL']->insert($refund), 'one open refund per payment');
        }
        $this->orders = [42 => self::intent(), 43 => self::intent(), 44 => self::intent(), 45 => self::intent(),
            47 => PaymentIntent::quote('xahau-xah-payment', 'XAHAU', 'testnet', 'XAH', 'EUR', 'XAH/EUR', 8.3333, 1.5, self::$merchant, self::TAG)];

        $this->assertSame([42, 43], array_keys($this->facade()->followedUpOrders()));
    }

    /**
     * Plan §11 step 4: a payment that arrived after the refund is told, and counted
     */
    public function testAPaymentAfterTheRefundIsToldAndCounted(): void
    {
        $refund = self::aRefund(1, platformReference: '42');
        $this->refunds['XRPL']->insert($refund);
        $this->paid('B', '1500000');

        $told = $this->facade()->lookForPaymentsAfter([42 => self::intent()]);

        $this->assertSame(1, $told);
        $this->assertSame([['finding', $refund->id, RefundFinding::PAYMENT_AFTER_REFUND]], $this->told);
    }

    private static function executedRefund(Refund $refund): Refund
    {
        return $refund->executed(
            str_pad(strtoupper(ltrim($refund->id, '0')), 64, 'C', STR_PAD_LEFT),
            22_475_200,
            time(),
            self::$merchant,
            LedgerAmount::native('1.5'),
            Refund::MATCHED_BY_REFERENCE,
            time()
        );
    }

    private function facade(): RefundFacade
    {
        $cache = new InMemoryCache();
        $factory = new HttpFactory();
        $clients = $reconcilers = $throttles = [];
        foreach (['XRPL', 'XAHAU'] as $chain) {
            $clients[$chain] = new XrplClient($this->http, $factory, $factory, $chain);
            $reconcilers[$chain] = new RefundReconciler(
                $clients[$chain],
                $this->refunds[$chain],
                $this->logger,
                null,
                $cache,
                $chain
            );
            $throttles[$chain] = new SyncThrottle($cache, $this->logger, chain: $chain, purpose: 'refund');
        }
        $services = new RefundServices(
            new ChainServices($clients, [], [], []),
            $this->createStub(DeploymentConfig::class),
            $this->logger,
            $this->payments,
            $this->refunds,
            $reconcilers,
            $throttles
        );

        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('syncAccount')->willReturnCallback(
            function (string $chain, string $account, string $network, bool $throttled): string {
                $this->syncs[] = [$chain, $account, $network, $throttled];

                return $throttled ? OrderPaymentService::SYNC_DONE : OrderPaymentService::SYNC_FAILED;
            }
        );
        $orderPayments->method('getOrderById')->willReturnCallback(function (int $id): OrderInterface {
            if (!isset($this->orders[$id])) {
                throw new RuntimeException('no such order');
            }
            $order = $this->createStub(OrderInterface::class);
            $order->method('getEntityId')->willReturn((string) $id);

            return $order;
        });
        $orderPayments->method('readPaymentIntent')->willReturnCallback(
            fn (OrderInterface $order): ?PaymentIntent => $this->orders[(int) $order->getEntityId()] ?? null
        );
        $notifier = $this->createStub(RefundNotifier::class);
        $notifier->method('finding')->willReturnCallback(function (Refund $refund, RefundFinding $finding): void {
            $this->told[] = ['finding', $refund->id, $finding->code];
        });
        $notifier->method('destinationEntered')->willReturnCallback(function (Refund $refund): void {
            $this->told[] = ['destination', $refund->id];
        });

        $booking = $this->createStub(RefundBooking::class);
        $booking->method('book')->willReturnCallback(function (Refund $refund): Refund {
            $this->booked[] = $refund->id;

            return $refund->isExecuted() ? $refund->booked(1_800_000_300, 'booked') : $refund;
        });

        $lockManager = $this->createStub(LockManagerInterface::class);
        $lockManager->method('lock')->willReturnCallback(function (string $name, int $timeout): bool {
            $this->locks[] = sprintf('lock %s %d, %d asked', $name, $timeout, count($this->http->requestedUris));

            return $this->lockFree;
        });
        $lockManager->method('unlock')->willReturnCallback(function (string $name): bool {
            $this->locks[] = sprintf('unlock %s, %d asked', $name, count($this->http->requestedUris));

            return true;
        });

        return new RefundFacade($services, $orderPayments, $notifier, new Explorer(), $this->logger, $booking, $lockManager);
    }

    /**
     * A payment of the customer to the merchant's tag, stored as the sync stores one
     *
     * @param string|array<string, string> $delivered
     */
    private function paid(string $digit, string|array $delivered, string $network = 'testnet', string $result = 'tesSUCCESS'): void
    {
        $this->payments['XRPL']->saveTransactions([new XrplTransaction(
            network: $network,
            ledgerIndex: (string) (22_475_000 + ord($digit)),
            hash: str_repeat($digit, 64),
            ctid: 'C0000FA000010001',
            account: self::$customer,
            destination: self::$merchant,
            destinationTag: self::TAG,
            date: 848500511,
            meta: ['TransactionResult' => $result, 'delivered_amount' => $delivered],
            tx: ['TransactionType' => 'Payment', 'Account' => self::$customer, 'Destination' => self::$merchant],
        )]);
    }

    private function orderRefundRequest(): RefundRequest
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn('42');
        $order->method('getGrandTotal')->willReturn('12.5');

        return $this->facade()->request($order, self::intent(), 'admin', [
            'sourceHash' => str_repeat('A', 64),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '1',
            'ownWalletConfirmed' => true,
        ]);
    }

    private static function intent(): PaymentIntent
    {
        return PaymentIntent::fromArray([
            'schema_version' => 1,
            'type' => 'xrp-payment',
            'chain' => 'XRPL',
            'network' => 'testnet',
            'base_asset' => 'XRP',
            'quote_currency' => 'EUR',
            'pairing' => 'XRP/EUR',
            'exchange_rate' => 8.3333,
            'amount_requested' => 1.5,
            'destination_account' => self::$merchant,
            'destination_tag' => self::TAG,
        ]);
    }
}
