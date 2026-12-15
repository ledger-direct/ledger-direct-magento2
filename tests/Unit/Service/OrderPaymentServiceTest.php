<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Payment\AssetNotAcceptedException;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntentService;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Price\OraclesDisagreeException;
use Hardcastle\LedgerDirect\Core\Price\PriceService;
use Hardcastle\LedgerDirect\Core\Xrpl\DestinationTagService;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Helper\SystemConfig;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Port\MagentoConfigProvider;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\OrderFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Hardcastle\LedgerDirect\Model\PaymentMethods;

/**
 * Adapter-level tests: the core services are the real ones, only the edges the platform
 * owns are stubbed (HTTP, the transaction repository port, Magento's order repository).
 * What is asserted here is the adapter's job - that an order is quoted in the right asset
 * and that the resulting PaymentIntent is written to, and read back from, the order
 * payment's additional_data.
 */
class OrderPaymentServiceTest extends TestCase
{
    private const DESTINATION_ACCOUNT = 'rTestnetMerchant';

    private const XAHAU_ACCOUNT = 'rXahauTestnetMerchant';

    /** Sequence 0 run through the core's fixed permutation. */
    private const FIRST_DESTINATION_TAG = 114729;

    /** @var XrplTransactionRepositoryInterface|MockObject */
    private $transactionRepository;

    /** @var XrplTransactionRepositoryInterface|MockObject the Xahau tables, shared with the XRPL ones in nothing */
    private $xahauRepository;

    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepository;

    /** @var LoggerInterface|MockObject */
    private $logger;

    /** @var array<int, array<string, mixed>> every additional_data payload written, decoded */
    private array $writtenAdditionalData = [];

    /** @var ResourceConnection|MockObject */
    private $resource;

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> every UPDATE */
    private array $updates = [];

    protected function setUp(): void
    {
        $this->transactionRepository = $this->createMock(XrplTransactionRepositoryInterface::class);
        $this->xahauRepository = $this->createMock(XrplTransactionRepositoryInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->writtenAdditionalData = [];
        $this->updates = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('update')->willReturnCallback(function (string $table, array $data, array $where): int {
            $this->updates[] = [$table, $data, $where];

            return 1;
        });
        $this->resource = $this->createStub(ResourceConnection::class);
        $this->resource->method('getConnection')->willReturn($connection);
        $this->resource->method('getTableName')->willReturnArgument(0);
    }

    /**
     * Plan §9, Shopware S3: a stored payment gets its intent written to additional_data alone, so
     * the copy of the order's refunds, and anything else loaded with the order, stays as it is
     */
    public function testAStoredPaymentGetsItsIntentWrittenToThatColumnAlone(): void
    {
        $this->transactionRepository->method('nextDestinationTagSequence')->willReturn(0);
        $this->orderRepository->expects($this->never())->method('save');

        $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', paymentId: 7));

        $this->assertCount(1, $this->updates);
        [$table, $data, $where] = $this->updates[0];
        $this->assertSame('sales_order_payment', $table);
        $this->assertSame(['additional_data'], array_keys($data));
        $this->assertSame(['entity_id = ?' => 7], $where);
        $this->assertSame(
            $this->writtenAdditionalData[0],
            json_decode($data['additional_data'], true),
            'the object carries what the table has, for the rest of the request'
        );
    }

    public function testTheRefundCopyIsWrittenToItsColumnAlone(): void
    {
        $payment = $this->createStub(OrderPaymentInterface::class);
        $payment->method('getEntityId')->willReturn(7);
        $copy = ['0a' => ['hash' => 'H', 'amount' => '1.5', 'currency' => 'XRP', 'issuer' => null,
            'purpose' => 'order_refund', 'executed_at' => '2027-01-15T08:00:00+00:00']];

        $this->createService()->writeRefundCopy($payment, $copy);

        $this->assertSame([[
            'sales_order_payment',
            [OrderPaymentService::REFUND_COPY_COLUMN => json_encode($copy, JSON_UNESCAPED_SLASHES)],
            ['entity_id = ?' => 7],
        ]], $this->updates);
    }

    public function testARefundCopyForAPaymentNotStoredIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService()->writeRefundCopy($this->createStub(OrderPaymentInterface::class), []);
    }

    public function testPrepareStoresASchemaV1QuoteOnTheOrderPayment(): void
    {
        $this->transactionRepository->expects($this->once())->method('nextDestinationTagSequence')->willReturn(0);
        $this->orderRepository->expects($this->once())->method('save');

        $order = $this->givenOrder('xrp_payment');

        $returned = $this->createService()->prepareOrderPayment($order);

        $intent = $this->writtenAdditionalData[0][OrderPaymentService::ADDITIONAL_DATA_KEY];

        // The stored record went through JSON, where a whole-number float may come back as an
        // int (serialize_precision) - PaymentIntent::fromArray() accepts both, so compare loosely.
        $this->assertEquals($returned->toArray(), $intent, 'the stored record is the one returned');
        $this->assertSame(PaymentIntent::SCHEMA_VERSION, $intent['schema_version']);
        $this->assertSame('schema_version', array_key_first($intent), 'the record describes itself first');
        $this->assertSame('xrp-payment', $intent['type']);
        $this->assertSame('XRPL', $intent['chain']);
        $this->assertSame('testnet', $intent['network']);
        $this->assertSame('XRP', $intent['base_asset']);
        $this->assertSame('EUR', $intent['quote_currency']);
        $this->assertSame('XRP/EUR', $intent['pairing']);
        $this->assertSame(2.5, $intent['exchange_rate']);
        $this->assertEquals(40.0, $intent['amount_requested']); // 100.00 EUR / 2.5
        $this->assertSame(self::DESTINATION_ACCOUNT, $intent['destination_account']);
        $this->assertSame(self::FIRST_DESTINATION_TAG, $intent['destination_tag']);
        $this->assertGreaterThan(time(), $intent['expiry']);
        $this->assertNull($intent['hash']);
        $this->assertNull($intent['amount_paid']);
    }

    /**
     * Stablecoins carry an XRPL issued-currency amount, not a bare number - the shape the
     * ledger needs to route the payment to the right issuer. A real (non-1:1) rate proves a
     * EUR store's amount is actually converted, not passed through as if pegged to EUR too.
     */
    public function testPrepareQuotesStablecoinsAsAnIssuedCurrencyAmount(): void
    {
        $this->transactionRepository->method('nextDestinationTagSequence')->willReturn(0);

        $this->createService()->prepareOrderPayment($this->givenOrder('xrpl_rlusd_payment'));

        $intent = $this->writtenAdditionalData[0][OrderPaymentService::ADDITIONAL_DATA_KEY];

        $this->assertSame('rlusd-payment', $intent['type']);
        $this->assertSame('RLUSD', $intent['base_asset']);
        $this->assertSame('RLUSD/EUR', $intent['pairing']);
        $this->assertSame([
            'currency' => '524C555344000000000000000000000000000000',
            'value' => '40.00',
            'issuer' => 'rpcFL7MzZvGYFCihoUx9nrhhgAp4nSDdvG', // testnet RLUSD issuer, from the core's registry
        ], $intent['amount_requested']);
    }

    /**
     * The payment page calls prepare on every view: a quote that is still valid must be handed
     * back untouched - no new price, no new tag, no write.
     */
    public function testPrepareKeepsAValidExistingQuote(): void
    {
        $stored = $this->givenStoredIntent(expiry: time() + 300);

        $this->transactionRepository->expects($this->never())->method('nextDestinationTagSequence');
        $this->orderRepository->expects($this->never())->method('save');

        $returned = $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', $stored));

        $this->assertSame($stored->toArray(), $returned->toArray());
    }

    /**
     * Once the quote has expired the price is fetched again, but the customer keeps the
     * destination tag they may already be looking at, or have a payment in flight against.
     */
    public function testPrepareRequotesAnExpiredQuoteButKeepsTheDestinationTag(): void
    {
        $stored = $this->givenStoredIntent(expiry: time() - 1);

        $this->transactionRepository->expects($this->never())->method('nextDestinationTagSequence');
        $this->orderRepository->expects($this->once())->method('save');

        $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', $stored), true);

        $intent = $this->writtenAdditionalData[0][OrderPaymentService::ADDITIONAL_DATA_KEY];

        $this->assertSame(4294967295, $intent['destination_tag']);
        $this->assertEquals(40.0, $intent['amount_requested'], 'the price is re-quoted (was 50.0 at 2.0)');
        $this->assertSame(2.5, $intent['exchange_rate']);
        $this->assertGreaterThan(time(), $intent['expiry']);
    }

    /**
     * The quote counts as expired from its expiry second on, as the core's PaymentStatus says:
     * the page shows `expired` in that second, so a refresh in it must quote again.
     */
    public function testPrepareRequotesInTheSecondTheQuoteExpires(): void
    {
        // The service reads the wall clock. Start early in a second, so the expiry written here
        // and the service's check see the same one; otherwise `<` would pass this test as well.
        while (fmod(microtime(true), 1.0) > 0.2) {
            usleep(10000);
        }
        $stored = $this->givenStoredIntent(expiry: time());

        $this->orderRepository->expects($this->once())->method('save');

        $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', $stored), true);

        $intent = $this->writtenAdditionalData[0][OrderPaymentService::ADDITIONAL_DATA_KEY];
        $this->assertGreaterThan(time(), $intent['expiry']);
    }

    /**
     * Rendering the page must not re-quote by itself: the customer has to see that the quote
     * ran out and ask for a new amount, or the page would never show `expired` and the
     * amount would change under them on every reload.
     */
    public function testPrepareHandsBackAnExpiredQuoteUnlessAskedToRequote(): void
    {
        $stored = $this->givenStoredIntent(expiry: time() - 1);

        $this->orderRepository->expects($this->never())->method('save');

        $returned = $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', $stored));

        $this->assertSame($stored->toArray(), $returned->toArray());
    }

    /**
     * Core 0.11.1 fails closed when the oracles disagree. For a new order nothing is stored,
     * and an expired quote stays exactly as it was - no stale rate takes its place.
     */
    public function testWithoutAPriceNothingIsStoredForANewOrder(): void
    {
        $this->orderRepository->expects($this->never())->method('save');

        try {
            $this->createService([], new StubHttpClient(2.5, coingeckoPrice: 5.0))
                ->prepareOrderPayment($this->givenOrder('xrp_payment'));
            $this->fail('expected the core to refuse a price');
        } catch (OraclesDisagreeException $exception) {
            $this->assertSame([], $this->writtenAdditionalData);
        }
    }

    public function testWithoutAPriceAnExpiredQuoteIsKeptAsItIs(): void
    {
        $stored = $this->givenStoredIntent(expiry: time() - 1);
        $this->orderRepository->expects($this->never())->method('save');

        $this->expectException(OraclesDisagreeException::class);

        $this->createService([], new StubHttpClient(2.5, coingeckoPrice: 5.0))
            ->prepareOrderPayment($this->givenOrder('xrp_payment', $stored), true);
    }

    public function testPrepareNeverTouchesASettledPayment(): void
    {
        $stored = $this->givenStoredIntent(expiry: time() - 1)->withFulfillment('HASH', 50.0, 'CTID');

        $this->orderRepository->expects($this->never())->method('save');

        $returned = $this->createService()->prepareOrderPayment($this->givenOrder('xrp_payment', $stored));

        $this->assertSame('HASH', $returned->hash);
    }

    public function testPrepareRejectsAnUnknownPaymentMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported payment method: checkmo');

        $this->createService()->prepareOrderPayment($this->givenOrder('checkmo'));
    }

    /**
     * The port wiring end to end: switching a payment method off in the admin stops the core
     * from quoting in that asset.
     */
    public function testPrepareRefusesAnAssetWhosePaymentMethodIsDisabled(): void
    {
        $this->expectException(AssetNotAcceptedException::class);

        $this->createService(['payment/xrpl_usdc_payment/active' => 0])
            ->prepareOrderPayment($this->givenOrder('xrpl_usdc_payment'));
    }

    public function testSyncRecordsTheSettlementOnTheStoredQuote(): void
    {
        $this->transactionRepository->method('getLastSyncedLedgerIndex')
            ->with(self::DESTINATION_ACCOUNT, 'testnet')->willReturn(null);
        $this->transactionRepository->expects($this->once())
            ->method('findTransactions')
            ->with(self::DESTINATION_ACCOUNT, 4294967295)
            ->willReturn([$this->givenLedgerTransaction(['delivered_amount' => '40000000'])]);
        $this->orderRepository->expects($this->once())->method('save');

        $fulfilled = $this->createService()->syncOrderTransaction(
            $this->givenOrder('xrp_payment', $this->givenStoredIntent())
        );

        $this->assertNotNull($fulfilled);
        $this->assertSame('HASH', $fulfilled->hash);
        $this->assertSame('CTID', $fulfilled->ctid);
        // 40000000 drops is 40 XRP - the adapter no longer converts this itself.
        $this->assertSame(40.0, $fulfilled->amountPaid);

        $intent = $this->writtenAdditionalData[0][OrderPaymentService::ADDITIONAL_DATA_KEY];
        $this->assertSame('HASH', $intent['hash']);
        $this->assertSame('CTID', $intent['ctid']);
        $this->assertEquals(40.0, $intent['amount_paid']);
        $this->assertSame(4294967295, $intent['destination_tag'], 'the quote part survives fulfillment');
    }

    /**
     * Not every transaction carrying this destination tag delivered money - an EscrowCreate
     * to the same account has no delivered amount. The core skips it (since 0.3 that is its
     * decision, not the adapter's), and the order stays unpaid rather than settling on a null.
     */
    public function testSyncIgnoresATransactionThatDeliveredNothing(): void
    {
        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->method('findTransactions')->willReturn([$this->givenLedgerTransaction([])]);
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertNull($this->createService()->syncOrderTransaction(
            $this->givenOrder('xrp_payment', $this->givenStoredIntent())
        ));
    }

    /**
     * A destination tag can carry a stray payment in another asset class next to the real
     * one. Before core 0.3 whichever row surfaced first was handed to withFulfillment(),
     * which rejects the wrong shape and aborted the sync - the order stayed open forever with
     * its real payment unexamined. Now the core picks the newest candidate of the quoted
     * asset class, regardless of which one is newer overall.
     */
    public function testAStrayPaymentInAnotherAssetClassIsSkippedInFavourOfTheRealOne(): void
    {
        $rlusd = ['currency' => '524C555344000000000000000000000000000000', 'value' => '1.16', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV'];
        $xrpTx = $this->givenLedgerTransaction(['delivered_amount' => '40000000'], hash: 'XRP_HASH', ledgerIndex: '1000');
        $rlusdTx = $this->givenLedgerTransaction(['delivered_amount' => $rlusd], hash: 'RLUSD_HASH', ledgerIndex: '2000');

        foreach ([[$rlusdTx, $xrpTx], [$xrpTx, $rlusdTx]] as $newestFirst) {
            $this->setUp();
            $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
            $this->transactionRepository->method('findTransactions')->willReturn($newestFirst);

            $fulfilled = $this->createService()->syncOrderTransaction(
                $this->givenOrder('xrp_payment', $this->givenStoredIntent())
            );

            $this->assertSame('XRP_HASH', $fulfilled?->hash);
            $this->assertSame(40.0, $fulfilled?->amountPaid);
        }
    }

    /**
     * A token with the right name from another issuer is a real payment attempt: the core hands
     * it back (right asset class), SettlementPolicy declares it non-settling with the whole
     * amount still due, and XrpPaymentService turns that into the wrong-token notice - rather
     * than skipping it and showing the customer nothing.
     */
    public function testAPaymentFromTheWrongIssuerIsReturnedButNeverSettles(): void
    {
        $requested = ['currency' => '524C555344000000000000000000000000000000', 'value' => '1.16', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV'];
        $wrongIssuer = ['currency' => '524C555344000000000000000000000000000000', 'value' => '1.16', 'issuer' => 'rSomebodyElse'];
        $intent = PaymentIntent::quote('rlusd-payment', 'XRPL', 'testnet', 'RLUSD', 'USD', 'RLUSD/USD', 1.0, $requested, self::DESTINATION_ACCOUNT, 4294967295, time() + 300);

        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->method('findTransactions')
            ->willReturn([$this->givenLedgerTransaction(['delivered_amount' => $wrongIssuer])]);

        $fulfilled = $this->createService()->syncOrderTransaction($this->givenOrder('xrpl_rlusd_payment', $intent));

        $this->assertNotNull($fulfilled, 'a genuine payment attempt reaches the order');
        $policy = new SettlementPolicy();
        $this->assertFalse($policy->isSettled($fulfilled));
        $this->assertSame('1.16', $policy->shortfall($fulfilled), 'nothing is credited');
    }

    public function testSyncWithoutAStoredQuoteReturnsNull(): void
    {
        $this->transactionRepository->expects($this->never())->method('findTransactions');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertNull($this->createService()->syncOrderTransaction($this->givenOrder('xrp_payment')));
    }

    public function testSyncReturnsAnAlreadySettledPaymentWithoutTouchingTheLedger(): void
    {
        $stored = $this->givenStoredIntent()->withFulfillment('HASH', 50.0, 'CTID');
        $httpClient = new StubHttpClient();

        $this->transactionRepository->expects($this->never())->method('findTransactions');

        $fulfilled = $this->createService(httpClient: $httpClient)
            ->syncOrderTransaction($this->givenOrder('xrp_payment', $stored));

        $this->assertSame('HASH', $fulfilled->hash);
        $this->assertSame([], $httpClient->requestedUris);
    }

    /**
     * The node being unreachable must not take the payment page down with it: the failure is
     * logged, and the order is still matched against what the cron synced earlier.
     */
    public function testSyncKeepsTheOrderPendingWhenTheNodeIsUnreachable(): void
    {
        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->expects($this->once())->method('findTransactions')->willReturn([]);
        $this->orderRepository->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('warning');

        $result = $this->createService(httpClient: new StubHttpClient(2.5, [], 503))
            ->syncOrderTransaction($this->givenOrder('xrp_payment', $this->givenStoredIntent()));

        $this->assertNull($result);
    }

    /**
     * Two partial payments on the tag pay the order together: amount_paid is their sum and
     * the intent records the newest contributing transaction.
     */
    public function testTwoPartialPaymentsAddUp(): void
    {
        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->method('findTransactions')->willReturn([
            $this->givenLedgerTransaction(['delivered_amount' => '30000000'], hash: 'SECOND', ledgerIndex: '2000'),
            $this->givenLedgerTransaction(['delivered_amount' => '20000000'], hash: 'FIRST', ledgerIndex: '1000'),
        ]);

        $fulfilled = $this->createService()->syncOrderTransaction(
            $this->givenOrder('xrp_payment', $this->givenStoredIntent())
        );

        $this->assertSame('SECOND', $fulfilled?->hash);
        $this->assertSame(50.0, $fulfilled?->amountPaid);
    }

    /**
     * The regression test for the guard that locked a partial payment in: once the first,
     * short payment was stored, every later sync handed back the same intent and the customer
     * who sent the rest was never settled.
     */
    public function testATopUpAfterAStoredPartialPaymentSettles(): void
    {
        $stored = $this->givenStoredIntent()->withFulfillment('FIRST', 20.0, 'CTID');

        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->expects($this->once())->method('findTransactions')->willReturn([
            $this->givenLedgerTransaction(['delivered_amount' => '30000000'], hash: 'SECOND', ledgerIndex: '2000'),
            $this->givenLedgerTransaction(['delivered_amount' => '20000000'], hash: 'FIRST', ledgerIndex: '1000'),
        ]);
        $this->orderRepository->expects($this->once())->method('save');

        $fulfilled = $this->createService()->syncOrderTransaction($this->givenOrder('xrp_payment', $stored));

        $this->assertSame('SECOND', $fulfilled?->hash);
        $this->assertSame(50.0, $fulfilled?->amountPaid);
        $this->assertTrue((new SettlementPolicy())->isSettled($fulfilled));
    }

    /**
     * The same for a payment in the wrong token: the right one, sent afterwards, must win.
     */
    public function testTheRightIssuerDisplacesAStoredWrongIssuerPayment(): void
    {
        $requested = ['currency' => '524C555344000000000000000000000000000000', 'value' => '1.16', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV'];
        $wrongIssuer = ['currency' => '524C555344000000000000000000000000000000', 'value' => '1.16', 'issuer' => 'rSomebodyElse'];
        $stored = PaymentIntent::quote('rlusd-payment', 'XRPL', 'testnet', 'RLUSD', 'USD', 'RLUSD/USD', 1.0, $requested, self::DESTINATION_ACCOUNT, 4294967295, time() + 300)
            ->withFulfillment('WRONG', $wrongIssuer, 'CTID');

        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->method('findTransactions')->willReturn([
            $this->givenLedgerTransaction(['delivered_amount' => $requested], hash: 'RIGHT', ledgerIndex: '2000'),
            $this->givenLedgerTransaction(['delivered_amount' => $wrongIssuer], hash: 'WRONG', ledgerIndex: '1000'),
        ]);

        $fulfilled = $this->createService()->syncOrderTransaction($this->givenOrder('xrpl_rlusd_payment', $stored));

        $this->assertSame('RIGHT', $fulfilled?->hash);
        $this->assertTrue((new SettlementPolicy())->isSettled($fulfilled));
    }

    /**
     * The status endpoint asks every few seconds; a hit that is already stored is not written again.
     */
    public function testAnUnchangedHitIsNotWrittenAgain(): void
    {
        $stored = $this->givenStoredIntent()->withFulfillment('FIRST', 20.0, 'CTID');

        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->method('findTransactions')->willReturn([
            $this->givenLedgerTransaction(['delivered_amount' => '20000000'], hash: 'FIRST', ledgerIndex: '1000'),
        ]);
        $this->orderRepository->expects($this->never())->method('save');

        $fulfilled = $this->createService()->syncOrderTransaction($this->givenOrder('xrp_payment', $stored));

        $this->assertSame('FIRST', $fulfilled?->hash);
        $this->assertSame(20.0, $fulfilled?->amountPaid);
    }

    /**
     * Throttled, the receiving account is synced once per interval however many orders or
     * polls ask; unthrottled (the cron) always syncs. Matching runs either way.
     */
    public function testAThrottledSyncHitsTheNodeOncePerInterval(): void
    {
        $httpClient = new StubHttpClient();
        $throttle = new SyncThrottle(new InMemoryCache(), new NullLogger());
        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $this->transactionRepository->expects($this->exactly(3))->method('findTransactions')->willReturn([]);

        $service = $this->createService(httpClient: $httpClient, throttle: $throttle);
        $order = $this->givenOrder('xrp_payment', $this->givenStoredIntent());

        $service->syncOrderTransaction($order, true);
        $service->syncOrderTransaction($order, true);
        $this->assertCount(1, $this->nodeRequests($httpClient), 'the second poll inside the window makes no node request');

        $service->syncOrderTransaction($order, false);
        $this->assertCount(2, $this->nodeRequests($httpClient), 'the cron is never throttled');
    }

    /**
     * What a sync came to, for the admin's "Refresh" and a refund's look: read, held back by the
     * throttle, or failed at the node, which is still logged and not thrown.
     */
    public function testASyncSaysWhatItCameTo(): void
    {
        $this->transactionRepository->method('getLastSyncedLedgerIndex')->willReturn(null);
        $throttle = new SyncThrottle(new InMemoryCache(), new NullLogger());
        $service = $this->createService(throttle: $throttle);

        $this->assertSame('synced', $service->syncAccount('XRPL', 'rAddr', 'testnet', true));
        $this->assertSame('throttled', $service->syncAccount('XRPL', 'rAddr', 'testnet', true));
        $this->assertSame('synced', $service->syncAccount('XRPL', 'rAddr', 'testnet', false));

        $this->logger->expects($this->once())->method('warning');
        $this->assertSame(
            'failed',
            $this->createService(httpClient: new StubHttpClient(2.5, [], 503))
                ->syncAccount('XRPL', 'rAddr', 'testnet', false)
        );
    }

    /**
     * @return string[]
     */
    private function nodeRequests(StubHttpClient $httpClient): array
    {
        return array_values(array_filter(
            $httpClient->requestedUris,
            static fn (string $uri): bool => !preg_match('/kraken|coingecko|binance/', $uri)
        ));
    }

    /**
     * A record that is not a readable schema v1 intent is a real problem, not an unpaid order.
     */
    public function testReadingAnUnversionedRecordFails(): void
    {
        $order = $this->givenOrder('xrp_payment', null, ['destination_account' => 'rAddr', 'destination_tag' => 1]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('schema_version');

        $this->createService()->readPaymentIntent($order);
    }

    public function testAXahauOrderIsQuotedOnXahauFromItsOwnTagCounter(): void
    {
        $this->xahauRepository->expects($this->once())->method('nextDestinationTagSequence')
            ->with(self::XAHAU_ACCOUNT)->willReturn(0);
        $this->transactionRepository->expects($this->never())->method('nextDestinationTagSequence');
        $httpClient = new StubHttpClient(0.01);

        $returned = $this->createService([], $httpClient)->prepareOrderPayment($this->givenOrder('xahau_xah_payment'));

        $this->assertSame('xahau-xah-payment', $returned->type);
        $this->assertSame('XAHAU', $returned->chain);
        $this->assertSame('XAH', $returned->baseAsset);
        $this->assertSame('testnet', $returned->network);
        $this->assertSame(self::XAHAU_ACCOUNT, $returned->destinationAccount);
        $this->assertSame(self::FIRST_DESTINATION_TAG, $returned->destinationTag);
        $this->assertSame('XAHAU', $this->writtenAdditionalData[0]['xrpl']['chain']);
        // XAH is quoted from Coingecko and Bitrue, never from the XRP oracles.
        $this->assertNotEmpty(array_filter($httpClient->requestedUris, fn (string $uri) => str_contains($uri, 'ids=xahau')));
        $this->assertEmpty(array_filter($httpClient->requestedUris, fn (string $uri) => str_contains($uri, 'kraken')));
    }

    public function testAXahauOrderIsSyncedFromXahauIntoItsOwnTable(): void
    {
        $stored = PaymentIntent::quote(
            'xahau-xah-payment', 'XAHAU', 'testnet', 'XAH', 'EUR', 'XAH/EUR', 0.01, 50.0, self::XAHAU_ACCOUNT, 4294967295, time() + 300
        );
        $httpClient = new StubHttpClient(0.01);
        $this->xahauRepository->expects($this->once())->method('getLastSyncedLedgerIndex')
            ->with(self::XAHAU_ACCOUNT, 'testnet')->willReturn(null);
        $this->xahauRepository->expects($this->once())->method('findTransactions')->with(self::XAHAU_ACCOUNT, 4294967295)
            ->willReturn([$this->givenLedgerTransaction(['delivered_amount' => '50000000'], destination: self::XAHAU_ACCOUNT)]);
        $this->transactionRepository->expects($this->never())->method('getLastSyncedLedgerIndex');
        $this->transactionRepository->expects($this->never())->method('findTransactions');

        $fulfilled = $this->createService([], $httpClient)->syncOrderTransaction($this->givenOrder('xahau_xah_payment', $stored));

        $this->assertNotNull($fulfilled);
        $this->assertSame('HASH', $fulfilled->hash);
        $this->assertSame('XAHAU', $fulfilled->chain);
        $this->assertNotEmpty(
            array_filter($httpClient->requestedUris, fn (string $uri) => str_contains($uri, 'xahau-test.net')),
            'the sync asks a Xahau node'
        );
        $this->assertEmpty(array_filter($httpClient->requestedUris, fn (string $uri) => str_contains($uri, 'altnet.rippletest.net')));
    }

    /**
     * @param array<string, mixed> $configOverrides config path => value
     */
    private function createService(
        array $configOverrides = [],
        ?StubHttpClient $httpClient = null,
        ?SyncThrottle $throttle = null
    ): OrderPaymentService {
        $httpClient ??= new StubHttpClient(2.5);
        $httpFactory = new HttpFactory();

        $config = $configOverrides + [
            'payment/ledger_direct/use_testnet' => 1,
            'payment/ledger_direct/xrpl_testnet_account' => self::DESTINATION_ACCOUNT,
            'payment/ledger_direct/xrpl_mainnet_account' => 'rMainnetMerchant',
            'payment/ledger_direct/quote_expiry' => 300,
            'payment/xrp_payment/active' => 1,
            'payment/xrpl_rlusd_payment/active' => 1,
            'payment/xrpl_usdc_payment/active' => 1,
            'payment/ledger_direct_xahau/use_testnet' => 1,
            'payment/ledger_direct_xahau/xahau_testnet_account' => self::XAHAU_ACCOUNT,
            'payment/ledger_direct_xahau/xahau_mainnet_account' => 'rXahauMainnetMerchant',
            'payment/xahau_xah_payment/active' => 1,
        ];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn (string $path) => isset($config[$path]) ? (string) $config[$path] : null
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(fn (string $path) => (bool) ($config[$path] ?? false));
        $context = $this->createMock(Context::class);
        $context->method('getScopeConfig')->willReturn($scopeConfig);
        $configProvider = new MagentoConfigProvider(new SystemConfig($context), new PaymentMethods());

        // Both chains' service sets as etc/di.xml builds them, the Xahau one on its own repository.
        $priceService = new PriceService($httpClient, $httpFactory, new NullLogger());
        $xrplClient = new XrplClient($httpClient, $httpFactory, $httpFactory);
        $xahauClient = new XrplClient($httpClient, $httpFactory, $httpFactory, 'XAHAU');
        $cache = new InMemoryCache();
        $chains = new ChainServices(
            ['XRPL' => $xrplClient, 'XAHAU' => $xahauClient],
            [
                'XRPL' => new SyncService($xrplClient, $this->transactionRepository, new NullLogger(), $cache),
                'XAHAU' => new SyncService($xahauClient, $this->xahauRepository, new NullLogger(), $cache, 'XAHAU'),
            ],
            [
                'XRPL' => $throttle ?? new SyncThrottle($cache, new NullLogger()),
                'XAHAU' => new SyncThrottle($cache, new NullLogger(), chain: 'XAHAU'),
            ],
            [
                'XRPL' => new PaymentIntentService(
                    $priceService,
                    new DestinationTagService($this->transactionRepository),
                    $configProvider
                ),
                'XAHAU' => new PaymentIntentService(
                    $priceService,
                    new DestinationTagService($this->xahauRepository),
                    $configProvider,
                    chain: 'XAHAU'
                ),
            ]
        );

        return new OrderPaymentService(
            $this->orderRepository,
            $this->createMock(OrderFactory::class),
            $chains,
            new SettlementPolicy(),
            $this->logger,
            new PaymentMethods(),
            $this->resource
        );
    }

    private function givenStoredIntent(?int $expiry = null): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 2.0,
            amountRequested: 50.0,
            destinationAccount: self::DESTINATION_ACCOUNT,
            // Deliberately at the top of XRPL's unsigned 32-bit tag range: the core issues
            // tags there, so the adapter must round-trip them.
            destinationTag: 4294967295,
            expiry: $expiry ?? time() + 300,
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function givenLedgerTransaction(
        array $meta,
        string $hash = 'HASH',
        string $ledgerIndex = '1000',
        string $destination = self::DESTINATION_ACCOUNT
    ): XrplTransaction {
        return new XrplTransaction(
            network: 'testnet',
            ledgerIndex: $ledgerIndex,
            hash: $hash,
            ctid: 'CTID',
            account: 'rSenderAccount',
            destination: $destination,
            destinationTag: 4294967295,
            date: 0,
            meta: $meta,
            tx: [],
        );
    }

    /**
     * @param array<string, mixed>|null $rawXrplData written verbatim under the storage key, bypassing PaymentIntent
     */
    private function givenOrder(
        string $paymentMethod,
        ?PaymentIntent $storedIntent = null,
        ?array $rawXrplData = null,
        ?int $paymentId = null
    ): OrderInterface {
        $additionalData = [];
        if ($storedIntent !== null) {
            $additionalData[OrderPaymentService::ADDITIONAL_DATA_KEY] = $storedIntent->toArray();
        }
        if ($rawXrplData !== null) {
            $additionalData[OrderPaymentService::ADDITIONAL_DATA_KEY] = $rawXrplData;
        }

        /** @var OrderPaymentInterface|MockObject $payment */
        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);
        $payment->method('getEntityId')->willReturn($paymentId);
        $payment->method('getAdditionalData')->willReturn($additionalData === [] ? '' : json_encode($additionalData));
        $payment->method('setAdditionalData')->willReturnCallback(function (string $json) use ($payment) {
            $this->writtenAdditionalData[] = json_decode($json, true);

            return $payment;
        });

        /** @var OrderInterface|MockObject $order */
        $order = $this->createMock(OrderInterface::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getTotalDue')->willReturn(100.0);
        $order->method('getIncrementId')->willReturn('100000042');

        return $order;
    }
}
