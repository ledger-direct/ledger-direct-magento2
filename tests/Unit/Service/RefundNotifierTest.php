<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What is told about a refund, where, and that telling never fails what it tells about
 */
class RefundNotifierTest extends TestCase
{
    use Refunds;

    /** @var array<int, array{0: string, 1: string, 2: string, 3: string}> refund id, chain, kind, text */
    private array $notices = [];

    /** @var array<int, array<string, mixed>> what each saved history row was given */
    private array $comments = [];

    /** @var array<int, array<string, mixed>> */
    private array $given = [];

    private RecordingLogger $logger;

    private ?RuntimeException $storeFails = null;

    private ?RuntimeException $historyFails = null;

    private bool $orderGone = false;

    /** Whether notices go through RefundNoticeStore::add() itself, onto a recording connection */
    private bool $realStore = false;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testAnEnteredDestinationIsToldWithWhoTheOrderTheAddressAndTheTag(): void
    {
        $this->notifier()->destinationEntered(
            self::aRefund(origin: RefundDestination::ORIGIN_STATED, tag: 7, createdBy: 'm.jansen')
        );

        $this->assertCount(1, $this->notices);
        [$refund, $chain, $kind, $text] = $this->notices[0];
        $this->assertSame([str_pad('1', 32, '0', STR_PAD_LEFT), 'XRPL', RefundNoticeStore::KIND_DESTINATION], [$refund, $chain, $kind]);
        $this->assertSame(
            'LedgerDirect: m.jansen created a refund of order 000000042 to a destination entered by hand: '
            . 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk, destination tag 7. It is not paid yet.',
            $text
        );
        $this->assertSame($text, $this->comments[0]['comment']);
        $this->assertSame(
            ['parent' => 42, 'entity' => 'order', 'status' => 'processing', 'customer' => 0, 'front' => 0],
            array_diff_key($this->comments[0], ['comment' => true])
        );
        $this->assertSame('LedgerDirect: refund created to an entered destination', $this->logger->records()[0]['message']);
    }

    public function testARefundBackToTheSenderIsNotTold(): void
    {
        $this->notifier()->destinationEntered(self::aRefund());

        $this->assertSame([], $this->notices);
        $this->assertSame([], $this->comments);
    }

    /**
     * A name is text: the order history renders a comment as HTML with some tags allowed, and a
     * name such as clerk<a took the rest of the sentence with it. The notice keeps the plain text;
     * the message escapes it where it shows it.
     */
    public function testANameIsWrittenAsTextNotMarkup(): void
    {
        $this->notifier()->destinationEntered(
            self::aRefund(origin: RefundDestination::ORIGIN_STATED, createdBy: 'clerk<a & "co"')
        );

        $this->assertStringStartsWith('LedgerDirect: clerk<a & "co" created', $this->notices[0][3]);
        $this->assertStringStartsWith(
            'LedgerDirect: clerk&lt;a &amp; &quot;co&quot; created a refund of order 000000042',
            $this->comments[0]['comment']
        );
        $this->assertStringEndsWith('without a destination tag. It is not paid yet.', $this->comments[0]['comment']);
    }

    /**
     * The notice table refuses what is not UTF-8 of the Basic Multilingual Plane; the notice is
     * written all the same, with U+FFFD in its place, and the comment carries the same text
     */
    public function testANameTheNoticeTableCannotHoldIsReplacedNotLost(): void
    {
        $this->realStore = true;

        $this->notifier()->destinationEntered(
            self::aRefund(origin: RefundDestination::ORIGIN_STATED, createdBy: "clerk \u{1F600} J\xC3")
        );

        $this->assertCount(1, $this->notices);
        $text = $this->notices[0][3];
        $this->assertStringStartsWith("LedgerDirect: clerk \u{FFFD} J\u{FFFD} created a refund of order 000000042", $text);
        $this->assertSame(1, preg_match('/^[\x{0}-\x{FFFF}]*\z/u', $text));
        $this->assertSame($text, $this->comments[0]['comment']);
        $this->assertSame([], array_filter(
            array_column($this->logger->records(), 'message'),
            static fn (string $message): bool => str_contains($message, 'could not be written')
        ));
    }

    public function testAFindingIsToldAsAFinding(): void
    {
        $this->notifier()->finding(self::aRefund(), self::aFinding(RefundFinding::AMOUNT_MISMATCH));

        $this->assertSame(RefundNoticeStore::KIND_FINDING, $this->notices[0][2]);
        $this->assertSame(
            'LedgerDirect: a transaction of the paying account concerns a refund of order 000000042 and did not '
            . 'execute it (amount_mismatch, ' . str_repeat('B', 64) . '). Open the order to see what happened.',
            $this->notices[0][3]
        );
        $this->assertSame($this->notices[0][3], $this->comments[0]['comment']);
        $this->assertSame('amount_mismatch', $this->logger->records()[0]['context']['finding']);
    }

    public function testAPaymentAfterARefundIsToldAsThat(): void
    {
        $this->notifier()->finding(self::aRefund(), self::aFinding(RefundFinding::PAYMENT_AFTER_REFUND));

        $this->assertStringStartsWith(
            'LedgerDirect: a payment arrived for order 000000042 after a refund of its money was created',
            $this->notices[0][3]
        );
    }

    /**
     * The notice and the comment are written each on its own; neither failing throws, and an order
     * that is gone leaves the notice without its number.
     */
    public function testTellingNeverFailsWhatItTellsAbout(): void
    {
        $this->storeFails = new RuntimeException('table missing');
        $this->notifier()->finding(self::aRefund(), self::aFinding(RefundFinding::DUPLICATE));
        $this->assertCount(1, $this->comments, 'the comment is written without the notice');

        $this->storeFails = null;
        $this->historyFails = new RuntimeException('history read-only');
        $this->notifier()->destinationEntered(self::aRefund(origin: RefundDestination::ORIGIN_STATED));
        $this->assertCount(1, $this->notices, 'the notice is written without the comment');

        $this->orderGone = true;
        $this->notifier()->finding(self::aRefund(), self::aFinding(RefundFinding::DUPLICATE));
        $this->assertStringContainsString('concerns a refund and did not execute it', $this->notices[1][3]);

        $messages = array_column($this->logger->records(), 'message');
        $this->assertContains('LedgerDirect: a notice about a refund could not be written', $messages);
        $this->assertContains('LedgerDirect: a comment about a refund could not be written to its order', $messages);
        $this->assertContains('LedgerDirect: the order of a refund could not be read for its notice', $messages);
    }

    private function notifier(): RefundNotifier
    {
        if ($this->realStore) {
            $store = $this->recordingStore();
        } else {
            $store = $this->createStub(RefundNoticeStore::class);
            $store->method('add')->willReturnCallback(function ($refund, string $kind, string $text): int {
                if ($this->storeFails !== null) {
                    throw $this->storeFails;
                }
                $this->notices[] = [$refund->id, $refund->chain, $kind, $text];

                return count($this->notices);
            });
        }

        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getStatus')->willReturn('processing');
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturnCallback(function (int $id) use ($order): OrderInterface {
            if ($this->orderGone || $id !== 42) {
                throw new NoSuchEntityException();
            }

            return $order;
        });

        $factory = $this->createStub(OrderStatusHistoryInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn () => $this->historyRow());
        $history = $this->createStub(OrderStatusHistoryRepositoryInterface::class);
        $history->method('save')->willReturnCallback(function (OrderStatusHistoryInterface $row) {
            if ($this->historyFails !== null) {
                throw $this->historyFails;
            }
            $this->comments[] = $this->given[spl_object_id($row)];

            return $row;
        });

        return new RefundNotifier($store, $orders, $history, $factory, new Escaper(), $this->logger);
    }

    /**
     * The store itself, with its checks, on a connection that records the rows it is given
     */
    private function recordingStore(): RefundNoticeStore
    {
        $connection = $this->createStub(Mysql::class);
        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            $chain = str_contains($table, 'xahau') ? 'XAHAU' : 'XRPL';
            $this->notices[] = [$row['refund_id'], $chain, $row['kind'], $row['text']];

            return 1;
        });
        $connection->method('lastInsertId')->willReturnCallback(fn (): string => (string) count($this->notices));
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new RefundNoticeStore($resourceConnection);
    }

    /**
     * A history row whose setters are remembered under its object id
     */
    private function historyRow(): OrderStatusHistoryInterface
    {
        $row = $this->createStub(OrderStatusHistoryInterface::class);
        $set = function (string $key) use ($row): callable {
            return function ($value) use ($row, $key) {
                $this->given[spl_object_id($row)][$key] = $value;

                return $row;
            };
        };
        $row->method('setParentId')->willReturnCallback($set('parent'));
        $row->method('setEntityName')->willReturnCallback($set('entity'));
        $row->method('setStatus')->willReturnCallback($set('status'));
        $row->method('setComment')->willReturnCallback($set('comment'));
        $row->method('setIsCustomerNotified')->willReturnCallback($set('customer'));
        $row->method('setIsVisibleOnFront')->willReturnCallback($set('front'));

        return $row;
    }
}
