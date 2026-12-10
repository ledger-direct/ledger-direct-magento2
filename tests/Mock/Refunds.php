<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;

/**
 * Refunds and findings as the core makes them, for tests that only pass them on
 */
trait Refunds
{
    private static string $merchant = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';

    private static string $customer = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';

    private static function aRefund(
        int $number = 1,
        string $chain = 'XRPL',
        string $origin = RefundDestination::ORIGIN_SENDER,
        ?int $tag = null,
        string $createdBy = 'admin',
        string $platformReference = '42'
    ): Refund {
        return Refund::request(
            id: str_pad(dechex($number), 32, '0', STR_PAD_LEFT),
            chain: $chain,
            network: 'testnet',
            purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: $platformReference,
            sourceHash: str_repeat('A', 64),
            serial: $number,
            payingAccount: self::$merchant,
            destination: new RefundDestination(
                self::$customer,
                $tag,
                $origin,
                $tag === null ? RefundDestination::ATTESTATION_OWN_WALLET : null
            ),
            amount: LedgerAmount::native('1.5'),
            reference: str_pad(strtoupper(dechex($number)), 64, '0', STR_PAD_LEFT),
            createdAt: 1_800_000_000,
            createdLedger: 22_475_000,
            createdBy: $createdBy,
        );
    }

    private static function aFinding(string $code, string $hashDigit = 'B'): RefundFinding
    {
        return new RefundFinding(
            code: $code,
            hash: str_repeat($hashDigit, 64),
            ledgerIndex: 22_475_100,
            account: self::$merchant,
            destination: self::$customer,
            destinationTag: null,
            delivered: LedgerAmount::native('1.5'),
            result: 'tesSUCCESS',
            transactionType: 'Payment',
            recordedAt: 1_800_000_100,
        );
    }
}
