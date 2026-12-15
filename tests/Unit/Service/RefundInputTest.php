<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use InvalidArgumentException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;

/**
 * The rules both entry points share, the REST routes and the admin pages: what a typed value is,
 * who asks, which order and which refund, and what a withdrawal came to
 */
class RefundInputTest extends TestCase
{
    use Refunds;

    /** @var string[] what was asked of the facade */
    private array $asked = [];

    /** @var PaymentIntent|InvalidArgumentException|null */
    private $intent;

    private ?Refund $stored = null;

    private ?RefundCancellation $cancellation = null;

    protected function setUp(): void
    {
        $this->intent = PaymentIntent::fromArray([
            'schema_version' => 1, 'type' => 'xrp-payment', 'chain' => 'XRPL', 'network' => 'testnet',
            'base_asset' => 'XRP', 'quote_currency' => 'EUR', 'pairing' => 'XRP/EUR', 'exchange_rate' => 2.0,
            'amount_requested' => 1.5, 'destination_account' => self::$merchant, 'destination_tag' => 1,
        ]);
        $this->stored = self::aRefund(1);
    }

    /**
     * Text stays as typed; a list (a form's `amount[]=`), a number, a boolean and text the record
     * cannot hold are refused, never cast; blanks are nothing
     */
    public function testATypedValueIsTextAsTyped(): void
    {
        $input = $this->input();

        $this->assertSame(' 1.50 ', $input->text(' 1.50 ', 'amount'));
        $this->assertNull($input->text('  ', 'amount'));
        $this->assertNull($input->text(null, 'amount'));
        foreach ([['1.5'], 1.5, 15, true, "1.5 \u{1F600}", "1.5\xC3"] as $value) {
            $this->assertRefused(RefundInputException::INVALID_REQUEST, fn () => $input->text($value, 'amount'), 'amount');
        }
        $this->assertRefused(RefundInputException::INVALID_REQUEST, fn () => $input->text(' ', 'hash', true), 'hash');
        $this->assertSame([], $this->asked);
    }

    public function testAConfirmationIsABooleanAndAPurposeOneOfTheCoresWords(): void
    {
        $input = $this->input();

        $this->assertTrue($input->flag(true, 'everything'));
        $this->assertFalse($input->flag(null, 'everything'));
        foreach (['true', 1, ['1']] as $value) {
            $this->assertRefused(RefundInputException::INVALID_REQUEST, fn () => $input->flag($value, 'everything'), 'everything');
        }

        $this->assertSame('surplus_return', $input->purpose('surplus_return', 'purpose'));
        foreach (['gift', 'Order_refund', ' order_refund', null] as $value) {
            $this->assertRefused(RefundInputException::INVALID_REQUEST, fn () => $input->purpose($value, 'purpose'), 'purpose');
        }
    }

    public function testAnOrderIdIsAPositiveIntegerOrItsDecimalText(): void
    {
        $input = $this->input();

        $this->assertSame('42', $input->orderId(42, 'orderId'));
        $this->assertSame('42', $input->orderId('42', 'orderId'));
        foreach ([0, -1, '042', '42 ', "42\n", '4.2', '12345678901', ['42']] as $value) {
            $this->assertRefused(RefundInputException::INVALID_REQUEST, fn () => $input->orderId($value, 'order_id'), 'order_id');
        }
    }

    /**
     * Trimmed and cut to the record's 190 bytes; a name the record cannot hold only stops a new
     * refund (LD-0103)
     */
    public function testTheUserWhoAsks(): void
    {
        $input = $this->input();

        $this->assertSame('m.jansen', $input->userName("  m.jansen\n"));
        $this->assertSame(str_repeat('ä', 95), $input->creatorName(str_repeat('ä', 100)));
        $this->assertSame("clerk \u{1F600}", $input->userName("clerk \u{1F600}"));
        foreach (['', '   ', null] as $name) {
            $this->assertRefused(RefundInputException::USER_REQUIRED, fn () => $input->userName($name));
            $this->assertRefused(RefundInputException::USER_REQUIRED, fn () => $input->creatorName($name));
        }
        $this->assertRefused(RefundInputException::USER_NAME_UNSUPPORTED, fn () => $input->creatorName("clerk \u{1F600}"));
    }

    public function testAnOrderIsRefundedThroughItsPaymentRecordOnAChainWithRefunds(): void
    {
        [$order, $intent] = $this->input()->order('42');
        $this->assertSame(42, (int) $order->getEntityId());
        $this->assertSame($this->intent, $intent);

        foreach (['7', '042', 42, ['42']] as $id) {
            $this->assertRefused(RefundInputException::ORDER_NOT_FOUND, fn () => $this->input()->order($id));
        }
        $this->intent = new InvalidArgumentException('Missing schema_version.');
        $this->assertRefused(RefundInputException::UNREADABLE_PAYMENT_RECORD, fn () => $this->input()->order('42'));
        $this->intent = null;
        $this->assertRefused(RefundInputException::NO_PAYMENT_RECORD, fn () => $this->input()->order('42'));
        $this->intent = PaymentIntent::fromArray(['chain' => 'STELLAR', 'type' => 'stellar-xlm-payment',
            'schema_version' => 1, 'network' => 'testnet', 'base_asset' => 'XLM', 'quote_currency' => 'EUR',
            'pairing' => 'XLM/EUR', 'exchange_rate' => 2.0, 'amount_requested' => 1.5,
            'destination_account' => 'G', 'destination_tag' => 1]);
        $this->assertRefused(RefundInputException::REFUNDS_NOT_SUPPORTED, fn () => $this->input()->order('42'));
    }

    /**
     * Only 32 hex digits in lower case are looked up: the table's collation would find an id in
     * upper case too
     */
    public function testARefundIsLookedUpByItsExactId(): void
    {
        $id = $this->stored->id;

        $this->assertSame($this->stored, $this->input()->refund($id));
        foreach ([strtoupper(str_pad('a', 32, '0')), ' ' . $id, $id . "\n", [$id], null] as $wrong) {
            $this->asked = [];
            $this->assertRefused(RefundInputException::REFUND_NOT_FOUND, fn () => $this->input()->refund($wrong));
            $this->assertSame([], $this->asked);
        }
        $this->assertRefused(RefundInputException::REFUND_NOT_FOUND, fn () => $this->input()->refund(str_repeat('f', 32)));
    }

    /**
     * What the core answered is read again: the look before the withdrawal may have booked the
     * refund since. Not withdrawn is never said as withdrawn.
     */
    public function testAWithdrawalSaysWhatTheRefundIsAfterwards(): void
    {
        $open = $this->stored;
        $paid = $open->executed(str_repeat('C', 64), 22_475_200, 1_800_000_200, self::$merchant,
            LedgerAmount::native('1.5'), Refund::MATCHED_BY_REFERENCE, 1_800_000_200);
        $cases = [
            'cancelled' => [$open->cancelled(1_800_000_100), true, $open->cancelled(1_800_000_100)],
            'executed' => [$paid, true, $paid],
            'not_verified' => [$open, false, $open],
            'conflict' => [$open, true, $open],
            // The core answered "still open"; the look booked it executed meanwhile.
            'executed, read again' => [$open, false, $paid],
        ];
        foreach ($cases as $case => [$answered, $complete, $now]) {
            $this->cancellation = new RefundCancellation($answered, new ReconcileResult(self::$merchant, 'testnet', $complete));
            $this->stored = $now;

            [$refund, $outcome] = $this->input()->withdraw($open);

            $this->assertSame(explode(',', $case)[0], $outcome, $case);
            $this->assertSame($now, $refund, $case);
        }

        $this->cancellation = new RefundCancellation(null);
        $this->assertRefused(RefundInputException::REFUND_NOT_FOUND, fn () => $this->input()->withdraw($open));
    }

    private function assertRefused(string $word, callable $call, ?string $field = null): void
    {
        try {
            $call();
            $this->fail($word . ' expected');
        } catch (RefundInputException $refusal) {
            $this->assertSame($word, $refusal->word());
            $this->assertSame($field, $refusal->field());
        }
    }

    private function input(): RefundInput
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('getOrderById')->willReturnCallback(
            static fn (int $id): OrderInterface => $id === 42 ? $order : throw new NoSuchEntityException()
        );
        $orderPayments->method('readPaymentIntent')->willReturnCallback(
            fn (): ?PaymentIntent => $this->intent instanceof InvalidArgumentException ? throw $this->intent : $this->intent
        );
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturnCallback(static fn (string $chain): bool => $chain !== 'STELLAR');
        $facade->method('find')->willReturnCallback(function (string $id): ?Refund {
            $this->asked[] = 'find ' . $id;

            return $this->stored?->id === $id ? $this->stored : null;
        });
        $facade->method('cancel')->willReturnCallback(fn (): RefundCancellation => $this->cancellation);

        return new RefundInput($orderPayments, $facade);
    }
}
