<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\ViewModel;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Model\QrCode;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;

/**
 * What a refund's tile shows, from the refund as the routes answer it: the request to sign only
 * while it is open, who entered a destination, and the record's findings as they are
 */
class ReceivedPaymentsTest extends TestCase
{
    use Refunds;

    private const EXPLORER = 'https://testnet.xrpl.org/transactions/';

    private const URI = 'https://xrplf.org/send?to=rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk&amount=1.5';

    public function testTheRequestToSignIsDrawnOnlyWhileTheRefundAwaitsExecution(): void
    {
        $refund = self::aRefund(1, tag: 7);
        $open = $this->tile($refund, self::URI);
        $qr = new QrCode();

        $this->assertSame([
            'uri' => self::URI,
            'qr' => $qr->dataUri(self::URI),
            'destinationQr' => $qr->dataUri(self::$customer),
            'tagQr' => $qr->dataUri('7'),
        ], $open['request']);
        $this->assertSame('Awaiting payment', $open['statusLabel']);

        // Withdrawn or paid, a request handed in by mistake is not drawn either.
        $this->assertNull($this->tile($refund->cancelled(1_800_000_200), self::URI)['request']);
        $paid = $refund->executed(
            str_repeat('C', 64),
            22_475_200,
            1_800_000_300,
            self::$merchant,
            LedgerAmount::native('1.5'),
            Refund::MATCHED_BY_REFERENCE,
            1_800_000_300
        );
        $this->assertNull($this->tile($paid, self::URI)['request']);
        $this->assertNull($this->tile($refund, null)['request']);
    }

    public function testATagLessRequestHasNoCodeForTheTag(): void
    {
        $this->assertNull($this->tile(self::aRefund(1), self::URI)['request']['tagQr']);
    }

    /**
     * Who entered a destination, whether it is the account the payment came from, and who vouched
     * for one without a tag (LD-0050), also once the refund is closed
     */
    public function testADestinationSomebodyEnteredSaysWhoAndWhetherItIsTheSender(): void
    {
        $entered = $this->tile(self::aRefund(1, origin: RefundDestination::ORIGIN_STATED, tag: 7, createdBy: 'clerk'), null);
        $this->assertTrue($entered['entered']);
        $this->assertFalse($entered['otherThanSender']);
        $this->assertFalse($entered['withoutTagConfirmed']);
        $this->assertSame('clerk', $entered['createdBy']);
        $this->assertSame('at 1800000000', $entered['createdOn']);

        $elsewhere = $this->tile(self::aRefund(1, origin: RefundDestination::ORIGIN_STATED), null, 'rNotTheCustomerNotTheCustomer11');
        $this->assertTrue($elsewhere['otherThanSender']);
        $this->assertTrue($elsewhere['withoutTagConfirmed']);

        $back = $this->tile(self::aRefund(1, tag: 7), null, 'rNotTheCustomerNotTheCustomer11');
        $this->assertFalse($back['entered']);
        $this->assertFalse($back['otherThanSender']);
        $this->assertFalse($back['withoutTagConfirmed']);
        $this->assertTrue($this->tile(self::aRefund(1), null)['withoutTagConfirmed']);

        // The sentence says what own_wallet means; an attestation the core may add later is not it
        $other = self::aRefund(1)->toArray();
        $other['destination']['attestation'] = 'later_kind';
        $tile = $this->presenter()->tile(['refund' => $other, 'paymentUri' => null], self::$customer, 'XRPL', '');
        $this->assertFalse($tile['withoutTagConfirmed']);
    }

    /**
     * Codes, results and notes are the record's English data; the template puts them in a sentence
     */
    public function testFindingsDeviationsAndTheBookingNoteStayAsTheRecordHasThem(): void
    {
        $failed = new RefundFinding(
            code: RefundFinding::FAILED_ATTEMPT,
            hash: str_repeat('D', 64),
            ledgerIndex: 22_475_100,
            account: self::$merchant,
            destination: self::$customer,
            destinationTag: null,
            delivered: null,
            result: 'tecNO_DST_INSUF_XRP',
            transactionType: 'Payment',
            recordedAt: 1_800_000_100,
        );
        $refund = self::aRefund(1)
            ->withFinding(self::aFinding(RefundFinding::TAG_MISMATCH))
            ->withFinding($failed)
            ->withFinding(self::aFinding(RefundFinding::PAYMENT_AFTER_REFUND, 'E'))
            ->executed(
                str_repeat('C', 64),
                22_475_200,
                1_800_000_300,
                'rOtherPayerOtherPayerOtherPay11',
                LedgerAmount::native('1.4'),
                Refund::MATCHED_BY_REFERENCE,
                1_800_000_300
            )
            ->booked(1_800_000_400, 'credit memo 100000001, partial');

        $tile = $this->tile($refund, null);

        $this->assertSame(['tag_mismatch', 'failed_attempt tecNO_DST_INSUF_XRP'], array_column($tile['findings'], 'what'));
        $this->assertSame(self::EXPLORER . str_repeat('B', 64), $tile['findings'][0]['explorerUrl']);
        $this->assertSame([self::$merchant], array_column($tile['paymentsAfter'], 'account'));
        $this->assertSame('other_account, amount', $tile['execution']['deviations']);
        $this->assertSame(self::EXPLORER . str_repeat('C', 64), $tile['execution']['explorerUrl']);
        $this->assertSame('1.4', $tile['execution']['delivered']);
        $this->assertSame('credit memo 100000001, partial', $tile['bookingNote']);
        $this->assertSame('at 1800000400', $tile['bookedOn']);
        $this->assertSame('Paid back', $tile['statusLabel']);
    }

    public function testATokenRefundIsNamedByItsTokenWithItsIssuer(): void
    {
        $issuer = 'rpcFL7MzZvGYFCihoUx9nrhhgAp4nSDdvG';
        $refund = self::aRefund(1, tag: 7)->toArray();
        $refund['asset'] = ['native' => false, 'currency' => '524C555344000000000000000000000000000000', 'issuer' => $issuer];

        $tile = $this->presenter()->tile(['refund' => $refund, 'paymentUri' => null], self::$customer, 'XRPL', self::EXPLORER);

        $this->assertSame('RLUSD', $tile['asset']);
        $this->assertSame($issuer, $tile['issuer']);
        $this->assertSame('XRP Ledger testnet', $tile['network']);
    }

    /**
     * Per purpose the most a new refund may ask for, as the core counts it; a purpose that is not
     * possible is not listed
     */
    public function testEachPaymentSaysWhatANewRefundMayAskForPerPurpose(): void
    {
        $view = $this->presenter()->present([
            'chain' => 'XRPL',
            'network' => 'testnet',
            'explorerBase' => self::EXPLORER,
            'refundsUnreadable' => false,
            'payments' => [[
                'hash' => str_repeat('A', 64),
                'sender' => self::$customer,
                'amount' => ['value' => '2', 'asset' => 'XRP', 'issuer' => null],
                'quotedAsset' => true,
                'date' => '2026-11-20T10:00:00+00:00',
                'explorerUrl' => self::EXPLORER . str_repeat('A', 64),
                'refunds' => [
                    'refunded' => '0',
                    'pending' => '0.5',
                    'refundable' => '1.5',
                    'limits' => ['order_refund' => '1', 'surplus_return' => '0.5'],
                    'requests' => [],
                ],
            ]],
        ]);

        $this->assertSame([
            ['purpose' => 'Refund of the order', 'most' => '1'],
            ['purpose' => 'Return of an overpayment', 'most' => '0.5'],
        ], $view['payments'][0]['refunds']['limits']);
        $this->assertSame('at ' . strtotime('2026-11-20T10:00:00+00:00'), $view['payments'][0]['receivedOn']);
    }

    /**
     * @return array<string, mixed>
     */
    private function tile(Refund $refund, ?string $uri, ?string $sender = null): array
    {
        return $this->presenter()->tile(
            ['refund' => $refund->toArray(), 'paymentUri' => $uri],
            $sender ?? self::$customer,
            'XRPL',
            self::EXPLORER
        );
    }

    private function presenter(): ReceivedPayments
    {
        $dates = $this->createStub(TimezoneInterface::class);
        $dates->method('formatDateTime')->willReturnCallback(
            static fn (\DateTimeInterface $date): string => 'at ' . $date->getTimestamp()
        );

        return new ReceivedPayments(new QrCode(), $dates);
    }
}
