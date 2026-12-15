<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Tests\Mock\InMemoryRefundServices;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use InvalidArgumentException;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Creditmemo\Item as CreditmemoItem;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The booking of an executed refund on its order, one test per row of plan §9: the core's refund
 * service over tables in memory, Magento's order and credit memo as stand-ins that refuse what
 * Magento refuses
 */
class RefundBookingTest extends TestCase
{
    use InMemoryRefundServices;
    use Refunds;

    private const SOURCE = 'ABCDEF0000000000000000000000000000000000000000000000000000000000';

    /** 2027-01-15T08:00:00Z */
    private const EXECUTED_AT = 1_800_000_000;

    private InMemoryRefundRepository $refunds;

    private InMemoryXrplTransactionRepository $payments;

    private RecordingLogger $logger;

    /** @var array<string, mixed> the order as the database has it */
    private array $order = [];

    /** @var array<int, array<string, mixed>> the credit memos made, with what they were made from */
    private array $creditmemos = [];

    /** @var array<int, array<string, mixed>> every copy written */
    private array $copies = [];

    /** @var string[] the history comments written */
    private array $comments = [];

    /** @var string[] what the booking did, in order */
    private array $calls = [];

    /** @var array<string, mixed> what the history comment was told besides its text */
    private array $historyFlags = [];

    /** @var int[] how many refunds were booked each time the order's lock was let go */
    private array $bookedAtUnlock = [];

    private bool $lockFree = true;

    private ?\Closure $whenCopying = null;

    protected function setUp(): void
    {
        $this->refunds = new InMemoryRefundRepository('XRPL');
        $this->payments = new InMemoryXrplTransactionRepository();
        $this->logger = new RecordingLogger();
        // 100.00 EUR quoted as 40 XRP, paid in full, invoiced; a physical item not shipped yet.
        $this->order = [
            'id' => 42, 'state' => 'processing', 'base_total_paid' => '100.0000', 'base_total_refunded' => null,
            'grand_total' => '100.0000', 'currency' => 'EUR', 'base_currency' => 'EUR', 'rate' => '1.0000',
            'can_ship' => true, 'canceled' => false, 'intent' => self::quote(),
        ];
        $this->payments->saveTransactions([new XrplTransaction(
            network: 'testnet', ledgerIndex: '22474990', hash: self::SOURCE, ctid: 'C0000FA000010001',
            account: self::$customer, destination: self::$merchant, destinationTag: 7, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '40000000'],
            tx: ['TransactionType' => 'Payment', 'Account' => self::$customer, 'Destination' => self::$merchant],
        )]);
    }

    public function testAFullRefundCreditsWhatIsLeftAndAVirtualOrderCloses(): void
    {
        $this->order['can_ship'] = false;

        $booked = $this->book($this->executed(1, '40'));

        $this->assertSame('credit memo 000000001, state closed', $booked->bookingNote);
        $this->assertSame('100.00', $this->creditmemos[0]['adjustment_positive']);
        $this->assertSame(self::hash(1), $this->creditmemos[0]['transaction_id']);
    }

    /**
     * Plan §9: a full refund credits the whole rest, whatever value was stated when it was made
     */
    public function testAFullRefundCreditsTheWholeRestWhateverItsStatedValue(): void
    {
        $this->order['can_ship'] = false;

        $this->book($this->executed(1, '40', fiat: ['90.00', 'EUR']));

        $this->assertSame('100.00', $this->creditmemos[0]['adjustment_positive']);
    }

    public function testAFullRefundLeavesAnOrderThatCanShipProcessingAndSaysSo(): void
    {
        $booked = $this->book($this->executed(1, '40'));

        $this->assertSame('credit memo 000000001, state processing, order can still ship', $booked->bookingNote);
    }

    /**
     * Plan D7: a full refund credits what is left even when it is worth more, here 44 XRP of a
     * 40 XRP (100.00 EUR) order the customer overpaid, worth 110.00
     */
    public function testAFullRefundWorthMoreThanWhatIsLeftCreditsWhatIsLeft(): void
    {
        $this->order['can_ship'] = false;
        $this->paid('44');

        $booked = $this->book($this->executed(1, '44'));

        $this->assertSame('credit memo 000000001, state closed', $booked->bookingNote);
        $this->assertSame('100.00', $this->creditmemos[0]['adjustment_positive']);
    }

    public function testAFullRefundAfterACreditMemoByHandCreditsWhatIsLeft(): void
    {
        $this->order = ['can_ship' => false, 'base_total_refunded' => '30.0000'] + $this->order;

        $booked = $this->book($this->executed(1, '40'));

        $this->assertSame('credit memo 000000001, state closed', $booked->bookingNote);
        $this->assertSame('70.00', $this->creditmemos[0]['adjustment_positive']);
    }

    public function testAFullRefundWithNothingLeftIsBookedUnchanged(): void
    {
        $this->order['base_total_refunded'] = '100.0000';

        $booked = $this->book($this->executed(1, '40'));

        $this->assertSame(RefundBooking::NOTE_NOTHING_LEFT, $booked->bookingNote, 'closed instead once Magento closed it');
        $this->assertSame([], $this->creditmemos);
    }

    /**
     * The core's deviation `amount` on a full refund: asked 30 XRP, delivered all 40, worth
     * 100.00 with 90.00 left after a credit memo by hand
     */
    public function testAFullExecutionThatDeliveredMoreThanAskedCreditsWhatIsLeft(): void
    {
        $this->order['base_total_refunded'] = '10.0000';

        $booked = $this->book($this->executed(1, '30', deliveredInstead: '40'));

        $this->assertSame('credit memo 000000001, state processing, order can still ship', $booked->bookingNote);
        $this->assertSame('90.00', $this->creditmemos[0]['adjustment_positive']);
    }

    public function testAPartialExecutionThatDeliveredMoreThanAskedCreditsWhatItDelivered(): void
    {
        $booked = $this->book($this->executed(1, '10', deliveredInstead: '12'));

        $this->assertSame('credit memo 000000001, partial, state processing', $booked->bookingNote);
        $this->assertSame('30.00', $this->creditmemos[0]['adjustment_positive'], '12 / 40 * 100');
    }

    public function testAPartialExecutionWorthMoreThanWhatIsLeftIsBookedUnchanged(): void
    {
        $this->order['base_total_refunded'] = '80.0000';

        $booked = $this->book($this->executed(1, '10', deliveredInstead: '12'));

        $this->assertSame('state unchanged, 20.00 EUR left to credit, 30.00 EUR refunded', $booked->bookingNote);
        $this->assertSame([], $this->creditmemos);
    }

    /**
     * Two order refunds of 24 and 16 XRP, both executed before either is booked: the core says
     * full for both, yet the first credits its own value and the last what is left, so each credit
     * memo matches its transaction
     */
    public function testOfTwoExecutionsBookedInOnePassTheLastCreditsWhatIsLeft(): void
    {
        $this->order['can_ship'] = false;
        $first = $this->executed(1, '24');
        $second = $this->executed(2, '16');

        $notes = [$this->book($first)->bookingNote, $this->book($second)->bookingNote];

        $this->assertSame(['credit memo 000000001, partial, state processing', 'credit memo 000000002, state closed'], $notes);
        $this->assertSame(
            [[self::hash(1), '60.00'], [self::hash(2), '40.00']],
            array_map(static fn (array $m): array => [$m['transaction_id'], $m['adjustment_positive']], $this->creditmemos)
        );
    }

    /**
     * 20.00 credited by hand, refunds worth 40.00 and 60.00: the first booking makes its credit
     * memo and fails after it. The second is the last to credit, as the first will credit nothing
     * more, and credits the 40.00 left; the first, tried again, books its own credit memo.
     */
    public function testARefundWhoseCreditMemoIsMadeButNotBookedLeavesTheRestToTheOther(): void
    {
        $this->order = ['can_ship' => false, 'base_total_refunded' => '20.0000'] + $this->order;
        $first = $this->executed(1, '16');
        $second = $this->executed(2, '24');

        $this->whenCopying = static fn () => throw new RuntimeException('Deadlock found');
        $this->assertFalse($this->book($first)->isBooked());
        $this->whenCopying = null;
        $this->book($second);
        $this->book($first);

        $this->assertSame(
            [[self::hash(1), '40.00'], [self::hash(2), '40.00']],
            array_map(static fn (array $m): array => [$m['transaction_id'], $m['adjustment_positive']], $this->creditmemos)
        );
        $this->assertSame('100.0000', $this->order['base_total_refunded']);
    }

    /**
     * Plan D8: what the tokens delivered are worth at the order's own rate, rounded down
     */
    public function testAPartialRefundCreditsItsValueInTheOrdersCurrencyRoundedDown(): void
    {
        $booked = $this->book($this->executed(1, '13.3333'));

        $this->assertSame('credit memo 000000001, partial, state processing', $booked->bookingNote);
        $this->assertSame('33.33', $this->creditmemos[0]['adjustment_positive'], '13.3333 / 40 * 100 = 33.33325');
    }

    public function testAValueStatedInTheOrdersCurrencyIsWhatIsCredited(): void
    {
        $this->book($this->executed(1, '10', fiat: ['12.345', 'EUR']));

        $this->assertSame('12.34', $this->creditmemos[0]['adjustment_positive']);
    }

    /**
     * The core's deviation `amount`: what the ledger delivered is what the refund is worth
     */
    public function testAnExecutionOfAnotherAmountIsWorthWhatItDelivered(): void
    {
        $this->book($this->executed(1, '10', fiat: ['30.00', 'EUR'], deliveredInstead: '4'));

        $this->assertSame('10.00', $this->creditmemos[0]['adjustment_positive'], '4 / 40 * 100, not the 30.00 stated');
    }

    /**
     * A credit memo's adjustment is a base amount: 25.00 EUR at 0.9 EUR per USD is 27.77 USD
     */
    public function testInAnotherBaseCurrencyTheBaseAmountIsCredited(): void
    {
        $this->order = ['base_currency' => 'USD', 'rate' => '0.9000', 'base_total_paid' => '111.1100'] + $this->order;

        $this->book($this->executed(1, '10'));

        $this->assertSame('27.77', $this->creditmemos[0]['adjustment_positive']);
    }

    /**
     * The two traps (plan §9): no quantities credit every item, no shipping amount all of it
     */
    public function testTheCreditMemoIsOverTheAmountAloneNoItemNoShipping(): void
    {
        $this->book($this->executed(1, '10'));

        $this->assertSame([11 => 0, 13 => 0], $this->creditmemos[0]['qtys'], 'every parent item, at 0; not the child');
        $this->assertSame(0, $this->creditmemos[0]['shipping_amount']);
        $this->assertSame(0, $this->creditmemos[0]['adjustment_negative']);
        $this->assertSame([0, 0], $this->creditmemos[0]['line_qtys'], 'a bundle line Magento gave a quantity keeps none');
        $this->assertSame(0, $this->creditmemos[0]['total_qty']);
        $this->assertSame(
            ['LedgerDirect: refund of 10 XRP, order_refund, transaction ' . self::hash(1), false, false],
            $this->creditmemos[0]['comment'],
            'hash, tokens and purpose; no mail (D10)'
        );
    }

    /**
     * @param array<string, mixed> $order
     * @dataProvider ordersThatTakeNoCreditMemo
     */
    #[DataProvider('ordersThatTakeNoCreditMemo')]
    public function testAnOrderThatTakesNoCreditMemoIsBookedUnchanged(array $order, string $note): void
    {
        $this->order = $order + $this->order;

        $booked = $this->book($this->executed(1, '10'));

        $this->assertSame($note, $booked->bookingNote);
        $this->assertSame([], $this->creditmemos);
        $this->assertCount(1, $this->copies, 'the copy is written all the same');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function ordersThatTakeNoCreditMemo(): array
    {
        return [
            'never invoiced' => [['state' => 'pending_payment', 'base_total_paid' => null], RefundBooking::NOTE_NOT_INVOICED],
            'canceled' => [['state' => 'canceled', 'canceled' => true], RefundBooking::NOTE_CANCELED],
            'closed' => [['state' => 'closed', 'base_total_refunded' => '100.0000'], RefundBooking::NOTE_CLOSED],
            'credited by hand' => [
                ['state' => 'complete', 'base_total_refunded' => '100.0000'],
                RefundBooking::NOTE_NOTHING_LEFT,
            ],
            'partly credited by hand, less left' => [
                ['base_total_refunded' => '80.0000'],
                'state unchanged, 20.00 EUR left to credit, 25.00 EUR refunded',
            ],
            'on hold' => [['state' => 'holded'], RefundBooking::NOTE_NO_CREDIT_MEMO . 'holded'],
            'another base currency, no rate' => [['base_currency' => 'USD', 'rate' => null], RefundBooking::NOTE_NO_RATE],
            'another base currency, rate 0' => [
                ['base_currency' => 'USD', 'rate' => '0.0000'],
                RefundBooking::NOTE_NO_RATE,
            ],
        ];
    }

    /**
     * LD-0052: returning a surplus or a wrong token gives back what was never the order's
     *
     * @dataProvider returns
     */
    #[DataProvider('returns')]
    public function testAReturnChangesNoStateAndIsCopied(string $purpose): void
    {
        $booked = $this->book($this->executed(1, '10', $purpose));

        $this->assertSame(RefundBooking::NOTE_NO_STATE_CHANGE . $purpose, $booked->bookingNote);
        $this->assertSame([], $this->creditmemos);
        $this->assertSame($purpose, $this->copies[0][$booked->id]['purpose']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function returns(): array
    {
        return ['surplus' => [Refund::PURPOSE_SURPLUS_RETURN], 'wrong asset' => [Refund::PURPOSE_WRONG_ASSET_RETURN]];
    }

    /**
     * LD-0094: what can never be booked is booked with a note and a log line, not tried forever
     */
    public function testWhatCanNeverBeBookedIsNotedAndLogged(): void
    {
        // Not from a payment the order's record shows: no refund counts for the order.
        $notCounted = $this->executed(3, '10', source: str_repeat('D', 64));
        $this->assertSame(RefundBooking::NOTE_NOT_COUNTED, $this->book($notCounted)->bookingNote);

        $this->order['intent'] = new InvalidArgumentException('Missing schema_version');
        $this->assertSame(RefundBooking::NOTE_NO_PAYMENT_RECORD, $this->book($this->executed(1, '10'))->bookingNote);

        $this->order['intent'] = PaymentIntent::quote('xahau-xah-payment', 'XAHAU', 'testnet', 'XAH', 'EUR', 'XAH/EUR', 2.5, 40.0, self::$merchant, 7);
        $this->assertSame(RefundBooking::NOTE_NO_PAYMENT_RECORD, $this->book($this->executed(2, '10'))->bookingNote);

        $this->order['id'] = null;
        $this->assertSame(RefundBooking::NOTE_ORDER_GONE, $this->book($this->executed(4, '10'))->bookingNote);

        $this->assertSame([], $this->creditmemos);
        $this->assertSame(
            ['error', 'error', 'error', 'warning'],
            array_column(array_filter($this->logger->records(), static fn (array $r): bool => $r['level'] !== 'info'), 'level')
        );
    }

    public function testABusyOrderIsLeftForTheNextRunWithoutANote(): void
    {
        $this->lockFree = false;
        $refund = $this->executed(1, '10');

        $after = $this->book($refund);

        $this->assertFalse($after->isBooked());
        $this->assertSame([], $this->creditmemos);
        $this->assertSame([$refund->id], array_map(fn (Refund $r) => $r->id, $this->service()->awaitingBooking('testnet')));

        $this->lockFree = true;
        $this->assertTrue($this->book($refund)->isBooked(), 'the claim was given back, the next run books it');
    }

    public function testARefundWorthLessThanACentIsBookedUnchanged(): void
    {
        $booked = $this->book($this->executed(1, '0.000001'));

        $this->assertSame(RefundBooking::NOTE_TOO_SMALL, $booked->bookingNote);
        $this->assertSame([], $this->creditmemos);
    }

    public function testAFailureGivesTheClaimBackAndNeverThrows(): void
    {
        $this->order['refuse'] = new LocalizedException(new Phrase('The most money available to refund is €0.00.'));
        $refund = $this->executed(1, '10');

        $after = $this->book($refund);

        $this->assertFalse($after->isBooked());
        $this->assertSame([$refund->id], array_map(fn (Refund $r) => $r->id, $this->service()->awaitingBooking('testnet')));
        $this->assertSame(['lock', 'unlock'], array_values(array_intersect($this->calls, ['lock', 'unlock'])));
    }

    /**
     * A credit memo is not safe to make twice: a try that failed after making it, and the claim
     * given back, finds it by the refund's hash the next time
     */
    public function testARefundIsCreditedOnceWhenItsBookingIsTriedAgain(): void
    {
        $refund = $this->executed(1, '10');
        $this->whenCopying = static fn () => throw new RuntimeException('Deadlock found');
        $this->assertFalse($this->book($refund)->isBooked());

        $this->whenCopying = null;
        $booked = $this->book($refund);

        $this->assertCount(1, $this->creditmemos);
        $this->assertSame('credit memo 000000001, partial, state processing', $booked->bookingNote);
    }

    /**
     * The claim ran out while this booking was at it and another one booked: nothing is booked twice
     */
    public function testABookingThatWasOvertakenBooksNothingMore(): void
    {
        $refund = $this->executed(1, '10');
        $this->whenCopying = function () use ($refund): void {
            $stored = $this->refunds->find($refund->id);
            $this->refunds->update($stored->booked(1_800_000_400, 'by another run'), $stored->version);
        };

        $after = $this->book($refund);
        $this->whenCopying = null;
        $this->book($refund);

        $this->assertFalse($after->isBooked());
        $this->assertSame('by another run', $this->refunds->find($refund->id)->bookingNote);
        $this->assertCount(1, $this->creditmemos);
        $this->assertContains('LedgerDirect: the booking of a refund was overtaken', array_column($this->logger->records(), 'message'));
    }

    /**
     * LD-0094 OP1: rebuilt from the table on every booking, so the newest copy has every refund
     */
    public function testTheCopyHoldsEveryExecutedRefundOfTheOrder(): void
    {
        $first = $this->book($this->executed(1, '10'));
        $this->executed(3, '1', executed: false);
        $second = $this->book($this->executed(2, '5'));

        $this->assertCount(2, $this->copies);
        $this->assertSame([$first->id, $second->id], array_keys($this->copies[1]));
        $this->assertSame([
            'hash' => self::hash(2),
            'amount' => '5',
            'currency' => 'XRP',
            'issuer' => null,
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'executed_at' => '2027-01-15T08:00:00+00:00',
        ], $this->copies[1][$second->id]);
    }

    /**
     * Plan §9: act, then the copy, then the one history line, then the refund is booked; all of
     * it under the order's settlement lock
     */
    public function testTheCopyIsWrittenAfterTheCreditMemoAndBeforeTheBooking(): void
    {
        $booked = $this->book($this->executed(1, '10'));

        $this->assertSame(['lock', 'credit memo', 'copy', 'history', 'unlock'], $this->calls);
        $this->assertSame([1], $this->bookedAtUnlock, 'booked before the lock is let go');
        $this->assertTrue($booked->isBooked());
        $this->assertSame(
            ['escaped(LedgerDirect: refund of 10 XRP executed on the ledger (order_refund, ' . self::hash(1)
                . '): credit memo 000000001, partial, state processing.)'],
            $this->comments
        );
        $this->assertSame(['notified' => 0, 'visible' => 0], $this->historyFlags, 'no mail, not on the storefront (D10)');
    }

    private function book(Refund $refund): Refund
    {
        return $this->booking()->book($refund);
    }

    private function booking(): RefundBooking
    {
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(function (string $name, int $timeout): bool {
            $this->assertSame(['ledger_direct_settle_42', 0], [$name, $timeout]);
            if ($this->lockFree) {
                $this->calls[] = 'lock';
            }

            return $this->lockFree;
        });
        $lock->method('unlock')->willReturnCallback(function (): bool {
            $this->calls[] = 'unlock';
            $this->bookedAtUnlock[] = count(array_filter(
                $this->refunds->storedRows(),
                static fn (array $row): bool => $row['booked_at'] !== null
            ));

            return true;
        });
        $orderFactory = $this->createStub(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn (): Order => $this->freshOrder());

        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('readPaymentIntent')->willReturnCallback(function (): ?PaymentIntent {
            if ($this->order['intent'] instanceof \Throwable) {
                throw $this->order['intent'];
            }

            return $this->order['intent'];
        });
        $orderPayments->method('writeRefundCopy')->willReturnCallback(function ($payment, array $copy): void {
            if ($this->whenCopying !== null) {
                ($this->whenCopying)();
            }
            $this->calls[] = 'copy';
            $this->copies[] = $copy;
        });

        $creditmemoFactory = $this->createStub(CreditmemoFactory::class);
        $creditmemoFactory->method('createByOrder')->willReturnCallback(
            fn (Order $order, array $data): Creditmemo => $this->creditmemo($data)
        );
        $creditmemos = $this->createStub(CreditmemoManagementInterface::class);
        $creditmemos->method('refund')->willReturnCallback(function (Creditmemo $creditmemo, bool $offline) {
            $this->assertTrue($offline);
            $this->refundLikeMagento($creditmemo);

            return $creditmemo;
        });

        $history = $this->createStub(OrderStatusHistoryInterfaceFactory::class);
        $history->method('create')->willReturnCallback(function (): OrderStatusHistoryInterface {
            $comment = $this->createStub(OrderStatusHistoryInterface::class);
            $comment->method('setComment')->willReturnCallback(function (string $text) use ($comment) {
                $this->comments[] = $text;

                return $comment;
            });
            foreach (['setIsCustomerNotified' => 'notified', 'setIsVisibleOnFront' => 'visible'] as $method => $flag) {
                $comment->method($method)->willReturnCallback(function ($value) use ($comment, $flag) {
                    $this->historyFlags[$flag] = $value;

                    return $comment;
                });
            }

            return $comment;
        });
        $historyRepository = $this->createStub(OrderStatusHistoryRepositoryInterface::class);
        $historyRepository->method('save')->willReturnCallback(function ($comment) {
            $this->calls[] = 'history';

            return $comment;
        });
        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn (string $text): string => 'escaped(' . $text . ')');

        return new RefundBooking(
            $this->inMemoryRefundServices(['XRPL' => $this->refunds], ['XRPL' => $this->payments], $this->logger),
            $orderPayments,
            $lock,
            $orderFactory,
            $this->createStub(OrderResource::class),
            $creditmemoFactory,
            $creditmemos,
            $history,
            $historyRepository,
            $escaper,
            $this->logger
        );
    }

    /**
     * The order as the database has it, with Magento's own answers to what it can do
     */
    private function freshOrder(): Order
    {
        $o = $this->order;
        $paid = (float) $o['base_total_paid'];
        $left = $paid - (float) $o['base_total_refunded'];
        $parent = $this->stubbed(Item::class, ['getItemId' => 11, 'getParentItemId' => null]);
        $child = $this->stubbed(Item::class, ['getItemId' => 12, 'getParentItemId' => 11]);
        $other = $this->stubbed(Item::class, ['getItemId' => 13, 'getParentItemId' => null]);
        $made = array_map(
            fn (array $m): Creditmemo => $this->stubbed(Creditmemo::class, [
                'getTransactionId' => $m['transaction_id'],
                'getIncrementId' => $m['increment_id'],
            ]),
            $this->creditmemos
        );

        return $this->stubbed(Order::class, [
            'getEntityId' => $o['id'],
            'getIncrementId' => '000000042',
            'getState' => $o['state'],
            'getStatus' => $o['state'],
            'isCanceled' => $o['canceled'],
            'canCreditmemo' => !$o['canceled'] && !in_array($o['state'], ['closed', 'holded'], true) && round($left, 2) > 0,
            'canShip' => $o['can_ship'],
            'getBaseTotalPaid' => $o['base_total_paid'],
            'getBaseTotalRefunded' => $o['base_total_refunded'],
            'getGrandTotal' => $o['grand_total'],
            'getOrderCurrencyCode' => $o['currency'],
            'getBaseCurrencyCode' => $o['base_currency'],
            'getBaseToOrderRate' => $o['rate'],
            'getAllItems' => [$parent, $child, $other],
            'getCreditmemosCollection' => $made,
            'getPayment' => $this->createStub(OrderPaymentInterface::class),
        ]);
    }

    /**
     * A stub that answers each named method with its value (createConfiguredStub() is PHPUnit 10's)
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $answers
     * @return T
     */
    private function stubbed(string $class, array $answers): object
    {
        $stub = $this->createStub($class);
        foreach ($answers as $method => $answer) {
            $stub->method($method)->willReturn($answer);
        }

        return $stub;
    }

    /**
     * @param array<string, mixed> $data what createByOrder() was given
     */
    private function creditmemo(array $data): Creditmemo
    {
        $creditmemo = $this->createStub(Creditmemo::class);
        $creditmemo->method('setTransactionId')->willReturnCallback(function (string $hash) use (&$data, $creditmemo) {
            $data['transaction_id'] = $hash;

            return $creditmemo;
        });
        $creditmemo->method('addComment')->willReturnCallback(
            function (string $text, bool $notify = false, bool $visible = false) use (&$data, $creditmemo) {
                $data['comment'] = [$text, $notify, $visible];

                return $creditmemo;
            }
        );
        // A bundle line Magento gave its invoiced quantity whatever qtys said, and a line at 0.
        $data['line_qtys'] = [1, 0];
        $lines = [];
        foreach (array_keys($data['line_qtys']) as $index) {
            $line = $this->createStub(CreditmemoItem::class);
            $line->method('setQty')->willReturnCallback(function ($qty) use (&$data, $index, $line) {
                $data['line_qtys'][$index] = $qty;

                return $line;
            });
            $lines[] = $line;
        }
        $creditmemo->method('getAllItems')->willReturn($lines);
        $creditmemo->method('setData')->willReturnCallback(function ($key, $value = null) use (&$data, $creditmemo) {
            $data[$key] = $value;

            return $creditmemo;
        });
        $creditmemo->method('getData')->willReturnCallback(function () use (&$data) {
            return $data;
        });
        $creditmemo->method('getIncrementId')->willReturnCallback(fn () => sprintf('%09d', count($this->creditmemos)));

        return $creditmemo;
    }

    /**
     * What CreditmemoService::refund() refuses and does, as far as the booking sees it
     */
    private function refundLikeMagento(Creditmemo $creditmemo): void
    {
        if (isset($this->order['refuse'])) {
            throw $this->order['refuse'];
        }

        $data = $creditmemo->getData();
        $refunded = (float) $this->order['base_total_refunded'] + (float) $data['adjustment_positive'];
        if (round($refunded, 2) > round((float) $this->order['base_total_paid'], 2)) {
            throw new LocalizedException(new Phrase('The most money available to refund is ...'));
        }

        $this->calls[] = 'credit memo';
        $data['increment_id'] = sprintf('%09d', count($this->creditmemos) + 1);
        $this->creditmemos[] = $data;
        $this->order['base_total_refunded'] = number_format($refunded, 4, '.', '');
        if (round($refunded, 2) >= round((float) $this->order['base_total_paid'], 2) && !$this->order['can_ship']) {
            $this->order['state'] = 'closed';
        }
    }

    /**
     * An order refund of the source payment, stored and executed with what it delivered
     *
     * @param array{string, string}|null $fiat amount and currency stated in the shop's currency
     * @param string|null $deliveredInstead what the ledger delivered when it was not what was asked
     */
    private function executed(
        int $number,
        string $delivered,
        string $purpose = Refund::PURPOSE_ORDER_REFUND,
        ?array $fiat = null,
        bool $executed = true,
        string $source = self::SOURCE,
        ?string $deliveredInstead = null
    ): Refund {
        $refund = Refund::request(
            id: str_pad(dechex($number), 32, '0', STR_PAD_LEFT),
            chain: 'XRPL',
            network: 'testnet',
            purpose: $purpose,
            platformReference: '42',
            sourceHash: $source,
            serial: $number,
            payingAccount: self::$merchant,
            destination: new RefundDestination(self::$customer, null, RefundDestination::ORIGIN_SENDER, RefundDestination::ATTESTATION_OWN_WALLET),
            amount: LedgerAmount::native($delivered),
            reference: str_pad(strtoupper(dechex($number)), 64, '0', STR_PAD_LEFT),
            createdAt: 1_799_999_000,
            createdLedger: 22_475_000,
            createdBy: 'admin',
            fiatAmount: $fiat[0] ?? null,
            fiatCurrency: $fiat[1] ?? null,
        );

        if ($executed) {
            $refund = $refund->executed(
                self::hash($number),
                22_475_100 + $number,
                self::EXECUTED_AT,
                self::$merchant,
                LedgerAmount::native($deliveredInstead ?? $delivered),
                Refund::MATCHED_BY_REFERENCE,
                time()
            );
        }
        $this->refunds->insert($refund);

        return $refund;
    }

    /**
     * The source payment as the only one, delivering this many XRP
     */
    private function paid(string $xrp): void
    {
        $this->payments = new InMemoryXrplTransactionRepository();
        $this->payments->saveTransactions([new XrplTransaction(
            network: 'testnet', ledgerIndex: '22474990', hash: self::SOURCE, ctid: 'C0000FA000010001',
            account: self::$customer, destination: self::$merchant, destinationTag: 7, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => (string) ((int) $xrp * 1_000_000)],
            tx: ['TransactionType' => 'Payment', 'Account' => self::$customer, 'Destination' => self::$merchant],
        )]);
    }

    private function service(): \Hardcastle\LedgerDirect\Core\Xrpl\RefundService
    {
        return $this->inMemoryRefundServices(['XRPL' => $this->refunds], ['XRPL' => $this->payments])->service('XRPL');
    }

    private static function hash(int $number): string
    {
        return str_pad((string) $number, 64, 'E', STR_PAD_LEFT);
    }

    private static function quote(): PaymentIntent
    {
        return PaymentIntent::quote('xrp-payment', 'XRPL', 'testnet', 'XRP', 'EUR', 'XRP/EUR', 2.5, 40.0, self::$merchant, 7);
    }
}
