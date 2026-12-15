<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\ViewModel;

use DateTimeImmutable;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Model\QrCode;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Throwable;

/**
 * Turns the received payments of an order (RefundFacade::payments()) into the plain values the
 * admin's LedgerDirect tab renders, a refund as a tile - the presenter behind
 * view/adminhtml/templates/order/view/tab/received-payments.phtml.
 *
 * Every amount is the core's decimal text; nothing here rounds or computes one. What it decides:
 *
 * - **The request to sign only while the refund awaits execution.** Its link and its QR codes (the
 *   request, the destination and the tag each by itself, for wallets that read no payment request)
 *   are drawn for an open refund alone: a paid or withdrawn request must not be scanned.
 * - **A destination somebody entered rests on that person** (LD-0050): who entered it and when,
 *   whether it is the account the payment came from, and who vouched for a destination without a
 *   tag. Said whenever the record says so, also once the refund is closed.
 * - **Findings, deviations and booking notes stay as the record has them**, English codes and
 *   notes as data inside a translated sentence.
 *
 * Every value here is plain text; the template escapes it.
 */
class ReceivedPayments
{
    /**
     * @var QrCode
     */
    private QrCode $qrCode;

    /**
     * @var TimezoneInterface
     */
    private TimezoneInterface $localeDate;

    /**
     * @param QrCode $qrCode
     * @param TimezoneInterface $localeDate
     */
    public function __construct(QrCode $qrCode, TimezoneInterface $localeDate)
    {
        $this->qrCode = $qrCode;
        $this->localeDate = $localeDate;
    }

    /**
     * What the tab shows
     *
     * @param array $answer RefundFacade::payments()
     * @return array
     */
    public function present(array $answer): array
    {
        $explorerBase = (string) ($answer['explorerBase'] ?? '');
        $payments = [];
        foreach ($answer['payments'] ?? [] as $payment) {
            $payments[] = $this->payment($payment, (string) $answer['chain'], $explorerBase);
        }

        return [
            'chain' => (string) $answer['chain'],
            'network' => (string) $answer['network'],
            'explorerBase' => $explorerBase,
            'refundsUnreadable' => (bool) ($answer['refundsUnreadable'] ?? false),
            'payments' => $payments,
        ];
    }

    /**
     * One received payment, with what can still go back and its refunds as tiles
     *
     * @param array $payment one of RefundFacade::payments()['payments']
     * @param string $chain
     * @param string $explorerBase
     * @return array
     */
    private function payment(array $payment, string $chain, string $explorerBase): array
    {
        $asset = (string) $payment['amount']['asset'];
        $refunds = $payment['refunds'] ?? null;
        $sender = (string) $payment['sender'];

        return [
            'hash' => (string) $payment['hash'],
            'explorerUrl' => $payment['explorerUrl'] ?? null,
            'sender' => $sender,
            'receivedOn' => $this->date(strtotime((string) $payment['date']) ?: null),
            'amount' => (string) $payment['amount']['value'],
            'asset' => $asset,
            'issuer' => $payment['amount']['issuer'] ?? null,
            'quotedAsset' => (bool) $payment['quotedAsset'],
            'refunds' => $refunds === null ? null : [
                'refunded' => (string) $refunds['refunded'],
                'pending' => (string) $refunds['pending'],
                'refundable' => (string) $refunds['refundable'],
                'limits' => array_map(
                    fn (string $purpose, string $most): array => [
                        'purpose' => $this->purpose($purpose),
                        'most' => $most,
                    ],
                    array_keys($refunds['limits']),
                    array_values($refunds['limits'])
                ),
                'tiles' => array_map(
                    fn (array $request): array => $this->tile($request, $sender, $chain, $explorerBase),
                    $refunds['requests']
                ),
            ],
        ];
    }

    /**
     * One refund, as its tile shows it
     *
     * @param array $request `{refund, paymentUri}`, as the routes answer a refund
     * @param string $sender the account the refunded payment came from
     * @param string $chain
     * @param string $explorerBase
     * @return array
     */
    public function tile(array $request, string $sender, string $chain, string $explorerBase): array
    {
        $refund = $request['refund'];
        $destination = $refund['destination'];
        $tag = $destination['tag'] === null ? null : (string) $destination['tag'];
        $entered = $destination['origin'] === RefundDestination::ORIGIN_STATED;
        $uri = (string) ($request['paymentUri'] ?? '');
        $open = $refund['status'] === Refund::STATUS_AWAITING_EXECUTION && $uri !== '';
        $execution = $refund['execution'];
        $findings = $paymentsAfter = [];
        foreach ($refund['findings'] as $finding) {
            $line = [
                'hash' => (string) $finding['hash'],
                'explorerUrl' => $this->explorerUrl($explorerBase, (string) $finding['hash']),
                'account' => (string) ($finding['account'] ?? ''),
                // The ledger's result says why a payment for the refund failed; for the rest it is a success.
                'what' => $finding['code'] === RefundFinding::FAILED_ATTEMPT
                    ? $finding['code'] . ' ' . $finding['result']
                    : (string) $finding['code'],
            ];
            if ($finding['code'] === RefundFinding::PAYMENT_AFTER_REFUND) {
                $paymentsAfter[] = $line;
            } else {
                $findings[] = $line;
            }
        }

        return [
            'id' => (string) $refund['id'],
            'status' => (string) $refund['status'],
            'statusLabel' => $this->status((string) $refund['status']),
            'version' => (int) $refund['version'],
            'purposeLabel' => $this->purpose((string) $refund['purpose']),
            'amount' => (string) $refund['amount'],
            'asset' => $this->currencyName((string) $refund['asset']['currency']),
            'issuer' => $refund['asset']['issuer'] ?? null,
            'network' => $this->chainLabel($chain) . ' ' . $refund['network'],
            'fiat' => $refund['fiat_amount'] === null ? null : $refund['fiat_amount'] . ' ' . $refund['fiat_currency'],
            'createdBy' => (string) $refund['created_by'],
            'createdOn' => $this->date((int) $refund['created_at']),
            'reason' => $refund['reason'],
            'payingAccount' => (string) $refund['paying_account'],
            'destination' => (string) $destination['account'],
            'tag' => $tag,
            'entered' => $entered,
            'otherThanSender' => $entered && $sender !== '' && $destination['account'] !== $sender,
            'withoutTagConfirmed' => $tag === null
                && $destination['attestation'] === RefundDestination::ATTESTATION_OWN_WALLET,
            'request' => !$open ? null : [
                'uri' => $uri,
                'qr' => $this->qrCode->dataUri($uri),
                'destinationQr' => $this->qrCode->dataUri((string) $destination['account']),
                'tagQr' => $tag === null ? null : $this->qrCode->dataUri($tag),
            ],
            'execution' => $execution === null ? null : [
                'hash' => (string) $execution['hash'],
                'explorerUrl' => $this->explorerUrl($explorerBase, (string) $execution['hash']),
                'delivered' => $execution['delivered_amount'],
                'paidOn' => $this->date($execution['executed_at']),
                'deviations' => implode(', ', $execution['deviations']),
            ],
            'bookedOn' => $this->date($refund['booking']['booked_at']),
            'bookingNote' => $refund['booking']['note'],
            'findings' => $findings,
            'paymentsAfter' => $paymentsAfter,
        ];
    }

    /**
     * What a refund is for, in the user's language; the code itself for one this version does not know
     *
     * @param string $purpose
     * @return string
     */
    public function purpose(string $purpose): string
    {
        return (string) match ($purpose) {
            Refund::PURPOSE_ORDER_REFUND => __('Refund of the order'),
            Refund::PURPOSE_SURPLUS_RETURN => __('Return of an overpayment'),
            Refund::PURPOSE_WRONG_ASSET_RETURN => __('Return of a wrong token'),
            default => $purpose,
        };
    }

    /**
     * Where a refund stands, in the user's language; the code itself for one this version does not know
     *
     * @param string $status
     * @return string
     */
    public function status(string $status): string
    {
        return (string) match ($status) {
            Refund::STATUS_AWAITING_EXECUTION => __('Awaiting payment'),
            Refund::STATUS_EXECUTED => __('Paid back'),
            Refund::STATUS_CANCELLED => __('Withdrawn'),
            default => $status,
        };
    }

    /**
     * A point in time in the admin's locale and time zone; null for none
     *
     * @param int|null $timestamp Unix time
     * @return string|null
     */
    private function date(?int $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }

        try {
            return $this->localeDate->formatDateTime((new DateTimeImmutable())->setTimestamp($timestamp));
        } catch (Throwable $error) {
            return gmdate('Y-m-d H:i', $timestamp) . ' UTC';
        }
    }

    /**
     * The explorer link of a transaction, or null where there is no explorer
     *
     * @param string $base
     * @param string $hash
     * @return string|null
     */
    private function explorerUrl(string $base, string $hash): ?string
    {
        return $base === '' || $hash === '' ? null : $base . $hash;
    }

    /**
     * The chain's name, or its code for a chain the catalogue does not know
     *
     * @param string $chain
     * @return string
     */
    private function chainLabel(string $chain): string
    {
        return ChainCatalog::has($chain) ? ChainCatalog::chain($chain)->label : $chain;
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
}
