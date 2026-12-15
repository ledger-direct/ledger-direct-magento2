<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;

/**
 * A sentence in the admin's language for each of the core's refund notices (RefundNotice)
 *
 * The context is the core's English data (an amount, a hash, a ledger result) and goes into the
 * sentence as it is. A code this version has no sentence for is named as it is. Plain text: whoever
 * shows it escapes it.
 */
class RefundNoticeText
{
    /**
     * The sentence for a notice
     *
     * @param string $code
     * @param array $context
     * @return string
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function text(string $code, array $context = []): string
    {
        $data = static fn (string $key): string => is_scalar($context[$key] ?? null) ? (string) $context[$key] : '';

        return (string) match ($code) {
            RefundNotice::SOURCE_NOT_FOUND => __('The payment could not be found on the ledger.'),
            RefundNotice::PURPOSE_NOT_ALLOWED => __('This payment cannot be paid back for that purpose.'),
            RefundNotice::AMOUNT_INVALID => __(
                'The amount cannot be read. Use digits and a point as decimal separator, '
                . 'with no more decimal places than the asset has.'
            ),
            RefundNotice::AMOUNT_EXCEEDS_REFUNDABLE => __(
                'The amount is more than can still go back from this payment (%1).',
                $data('refundable')
            ),
            RefundNotice::AMOUNT_EXCEEDS_SURPLUS => __(
                'The amount is more than the overpayment that can still be returned (%1).',
                $data('surplus')
            ),
            RefundNotice::FIAT_BASIS_MISMATCH => __(
                'The order\'s value no longer fits the quote the payment was made for. '
                . 'Enter the amount in the asset instead.'
            ),
            RefundNotice::DUPLICATE_OPEN_REFUND => __(
                'An open refund with the same destination, tag and amount exists already.'
            ),
            RefundNotice::CONFLICT => __('Another request for this payment came in at the same moment. Check again.'),
            RefundNotice::LEDGER_UNAVAILABLE => __(
                'The ledger could not be asked just now (%1). Try again in a moment.',
                $data('error')
            ),
            RefundNotice::DESTINATION_INVALID => __('The destination is not a valid account address.'),
            RefundNotice::DESTINATION_IS_PAYING_ACCOUNT => __('The destination is your own receiving account.'),
            RefundNotice::DESTINATION_IS_ISSUER => __('The destination is the issuer of the token.'),
            RefundNotice::TAG_REQUIRED => __('The destination account requires a destination tag.'),
            RefundNotice::TAG_INVALID => $this->tagInvalid($context['reason'] ?? null),
            RefundNotice::SENDER_MAY_BE_SHARED => $this->shared($context['reason'] ?? null, $data('source_tag')),
            RefundNotice::CONFIRMATION_REQUIRED => __(
                'Without a destination tag the refund needs your confirmation that the customer paid from '
                . 'a wallet of their own.'
            ),
            RefundNotice::DESTINATION_NOT_ACTIVATED => __('The destination account does not exist on the ledger.'),
            RefundNotice::DESTINATION_DEPOSIT_AUTH => __(
                'The destination takes payments from senders it has authorised and from no others. '
                . 'The payment may be refused.'
            ),
            RefundNotice::TRUSTLINE_MISSING => __(
                'The destination has no trust line for this token; the payment would be refused.'
            ),
            RefundNotice::TRUSTLINE_NOT_AUTHORIZED => __(
                'The issuer has not authorised the destination\'s trust line; the payment would be refused.'
            ),
            RefundNotice::TRUSTLINE_FROZEN => __(
                'The destination\'s trust line is frozen. The payment may be refused.'
            ),
            RefundNotice::TRUSTLINE_FULL => __(
                'The destination\'s trust line has reached its limit; the payment would be refused.'
            ),
            RefundNotice::ISSUER_FROZEN => __('The issuer has frozen the token; the payment would be refused.'),
            RefundNotice::TRANSFER_FEE => __(
                'The issuer charges a transfer fee. A wallet that sends exactly the amount asked for '
                . 'cannot pay this request.'
            ),
            RefundNotice::PAID_ACROSS_ASSETS => __(
                'The customer paid with another asset through the ledger\'s exchange. The refund is in the '
                . 'asset the shop received; the customer needs a trust line for it.'
            ),
            RefundNotice::CHECK_TAG_IN_WALLET => __(
                'The destination does not enforce the destination tag. Check the tag in the wallet before signing.'
            ),
            RefundNotice::PAID_BEFORE => __(
                'Your account has sent this destination a payment since the one being paid back (%1). It may '
                . 'have been paid back by hand: then name that transaction on the refund instead of paying again.',
                $data('hash')
            ),
            RefundNotice::PRIOR_PAYMENTS_NOT_CHECKED => __(
                'The payments of your account since then could not be read. '
                . 'An earlier payment to this destination may exist.'
            ),
            RefundNotice::REFUND_NOT_FOUND => __('The refund no longer exists.'),
            RefundNotice::ALREADY_EXECUTED => __('The refund is paid already.'),
            RefundNotice::TRANSACTION_NOT_FOUND => __('The ledger has no transaction with that hash.'),
            RefundNotice::TRANSACTION_NOT_VALIDATED => __(
                'The transaction is not validated yet. Try again in a moment.'
            ),
            RefundNotice::TRANSACTION_FAILED => __('The ledger refused that transaction (%1).', $data('result')),
            RefundNotice::TRANSACTION_MISMATCH => $this->mismatch($context['field'] ?? null),
            RefundNotice::TRANSACTION_ALREADY_ASSIGNED => __('That transaction paid another refund already.'),
            default => __('The request was not accepted (%1).', $code),
        };
    }

    /**
     * Why the sender may be an account many customers share
     *
     * @param mixed $reason requires_tag, source_tag or source_unreadable
     * @param string $sourceTag the payment's source tag, for source_tag
     * @return mixed
     */
    private function shared(mixed $reason, string $sourceTag): mixed
    {
        return match ($reason) {
            'requires_tag' => __(
                'The account the payment came from requires a destination tag: many customers may share it, '
                . 'as at an exchange. Without a tag the money would arrive there and belong to nobody.'
            ),
            'source_tag' => __(
                'The payment carried a source tag (%1): it probably came from an account many customers share, '
                . 'as at an exchange. No refund without a destination tag.',
                $sourceTag
            ),
            'source_unreadable' => __(
                'The payment could not be read from the ledger, so nobody can tell whether it came from a '
                . 'shared account. No refund without a destination tag.'
            ),
            default => __(
                'The account the payment came from may be shared by many customers. '
                . 'No refund without a destination tag.'
            ),
        };
    }

    /**
     * Why a typed destination tag cannot be used
     *
     * @param mixed $reason not_a_tag, repetition_differs or tag_without_destination
     * @return mixed
     */
    private function tagInvalid(mixed $reason): mixed
    {
        return match ($reason) {
            'not_a_tag' => __('The destination tag is not a whole number between 0 and 4294967295.'),
            'repetition_differs' => __('The two entries of the destination tag differ.'),
            'tag_without_destination' => __('A destination tag was entered without a destination.'),
            default => __('The destination tag is not valid.'),
        };
    }

    /**
     * In what a named transaction is not the refund's payment
     *
     * @param mixed $field type, destination, tag or asset
     * @return mixed
     */
    private function mismatch(mixed $field): mixed
    {
        return match ($field) {
            'type' => __('That transaction is not a payment.'),
            'destination' => __('That transaction did not go to the refund\'s destination.'),
            'tag' => __('That transaction does not carry the refund\'s destination tag.'),
            'asset' => __('That transaction is not in the refund\'s asset.'),
            default => __('That transaction did not pay this refund.'),
        };
    }
}
