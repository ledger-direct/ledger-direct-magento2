<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\RefundHold;
use Hardcastle\LedgerDirect\Tests\Mock\InMemoryRefundServices;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The hold as the core decides it on the refunds filed under the order (LD-0095, LD-0096)
 */
class RefundHoldTest extends TestCase
{
    use InMemoryRefundServices;
    use Refunds;

    private InMemoryRefundRepository $refunds;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->refunds = new InMemoryRefundRepository('XRPL');
        $this->logger = new RecordingLogger();
    }

    public function testAnOrderWithoutARefundIsNotHeld(): void
    {
        $this->assertNull($this->hold()->holdOn(self::intent(), 42));
    }

    public function testAnOpenRefundHoldsTheOrder(): void
    {
        $this->refunds->insert(self::aRefund(1));

        $this->assertSame(PaymentStatus::HOLD_OPEN, $this->hold()->holdOn(self::intent(), 42));
    }

    public function testAnExecutedRefundHoldsTheOrder(): void
    {
        $this->refunds->insert(self::executed(self::aRefund(1)));

        $this->assertSame(PaymentStatus::HOLD_EXECUTED, $this->hold()->holdOn(self::intent(), 42));
    }

    public function testAWithdrawnRefundHoldsNothing(): void
    {
        $this->refunds->insert(self::aRefund(1)->cancelled(1_800_000_050));

        $this->assertNull($this->hold()->holdOn(self::intent(), 42));
    }

    /**
     * LD-0052: only the refund of the order's money holds it; returning a surplus or a payment in
     * the wrong asset gives back what was never the order's
     */
    public function testReturnsHoldNothing(): void
    {
        $this->refunds->insert(self::withPurpose(self::aRefund(1), Refund::PURPOSE_SURPLUS_RETURN));
        $this->refunds->insert(self::withPurpose(self::executed(self::aRefund(2)), Refund::PURPOSE_WRONG_ASSET_RETURN));

        $this->assertNull($this->hold()->holdOn(self::intent(), 42));
    }

    public function testTheRefundsOfAnotherOrderHoldNothing(): void
    {
        $this->refunds->insert(self::aRefund(1, platformReference: '43'));

        $this->assertNull($this->hold()->holdOn(self::intent(), 42));
    }

    public function testAChainWithoutRefundsAsksNoTable(): void
    {
        $intent = PaymentIntent::quote('stellar-xlm-payment', 'STELLAR', 'testnet', 'XLM', 'EUR', 'XLM/EUR', 0.1, 10.0, 'GMERCHANT', 7);

        $this->assertNull($this->holdOver($this->unreadable())->holdOn($intent, 42));
    }

    /**
     * LD-0095 OP3: where "paid" would be set the caller must know; a page, a status answer and
     * the payment block show the order as without a refund, and the error is logged
     */
    public function testAnUnreadableTableIsTheCallersToDecideAndShowsNothing(): void
    {
        $hold = $this->holdOver($this->unreadable());

        $this->assertNull($hold->shown(self::intent(), 42));
        $this->assertSame(
            [['error', 'LedgerDirect: the refunds of an order could not be read, it is shown without them']],
            array_map(static fn (array $r): array => [$r['level'], $r['message']], $this->logger->records())
        );

        $this->expectException(RuntimeException::class);
        $hold->holdOn(self::intent(), 42);
    }

    private function hold(): RefundHold
    {
        return $this->holdOver($this->refunds);
    }

    private function holdOver(RefundRepositoryInterface $refunds): RefundHold
    {
        return new RefundHold($this->inMemoryRefundServices(['XRPL' => $refunds]), $this->logger);
    }

    private function unreadable(): RefundRepositoryInterface
    {
        $refunds = $this->createStub(RefundRepositoryInterface::class);
        $refunds->method('findByPlatformReference')->willThrowException(new RuntimeException('table gone'));

        return $refunds;
    }

    private static function executed(Refund $refund): Refund
    {
        return $refund->executed(
            str_repeat('C', 64),
            22_475_100,
            1_800_000_100,
            self::$merchant,
            LedgerAmount::native('1.5'),
            Refund::MATCHED_BY_REFERENCE,
            1_800_000_100
        );
    }

    private static function withPurpose(Refund $refund, string $purpose): Refund
    {
        return Refund::fromRow(['purpose' => $purpose] + $refund->toRow(), $refund->chain);
    }

    private static function intent(): PaymentIntent
    {
        return PaymentIntent::quote('xrp-payment', 'XRPL', 'testnet', 'XRP', 'EUR', 'XRP/EUR', 0.5, 3.0, self::$merchant, 7);
    }
}
