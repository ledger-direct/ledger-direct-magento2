<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Api;

/**
 * Refunds of LedgerDirect payments over Magento's REST API, under `/V1/ledger-direct/`
 *
 * For admin users only, with their admin token: who asks is a person, and a refund names them
 * (LD-0092). An integration or any other caller gets 403 `user_required` before anything is read.
 * An admin user whose name has a character outside the Basic Multilingual Plane (an emoji) can read
 * but not preview or create: the refund records the name, and the answer is 403
 * `user_name_unsupported`.
 * Reading needs "Sales > Orders > Actions > View", refunding "… > Edit" (etc/webapi.xml).
 *
 * The answers carry the same words as the other LedgerDirect plugins: `{refund, paymentUri}` for a
 * refund, with `sync` or `outcome` where a route has one; an error as `{message, parameters}`,
 * where `parameters.error` is the word (`invalid_request` with `field`, `user_required`,
 * `user_name_unsupported`, `order_not_found`, `refund_not_found`, `no_payment_record`, `unreadable_payment_record`,
 * `refunds_not_supported`, `refund_refused` with `notices`).
 *
 * Every value typed for a refund is passed as JSON text: an amount, a tag, its repetition, a fiat
 * amount and a hash given as a JSON number are refused, as a number may have been rounded on its
 * way, and so is text with a character outside the Basic Multilingual Plane (`invalid_request`).
 * The confirmations are JSON booleans. What the shop knows is never taken from the body: the
 * order's value, the reference the refund is filed under and who asks.
 *
 * The parameters are `mixed` so that Magento passes them as they were sent; a `string` parameter
 * would turn the number 12.10 into the text "12.1" before it is seen here.
 *
 * @api
 */
interface RefundManagementInterface
{
    /**
     * The payments received for an order, each with its refunds
     *
     * @param string $orderId the order's entity id
     * @return mixed
     */
    public function payments(string $orderId);

    /**
     * Reads the order's receiving account from the ledger (throttled), then answers as payments()
     *
     * With `sync`: `synced`, `throttled` or `failed`.
     *
     * @param string $orderId
     * @return mixed
     */
    public function refresh(string $orderId);

    /**
     * What a refund would do; stores nothing
     *
     * @param mixed $orderId the order's entity id, a JSON integer or decimal text
     * @param mixed $sourceHash the payment the refund returns money of
     * @param mixed $purpose order_refund, surplus_return or wrong_asset_return
     * @param mixed $amount text
     * @param mixed $fiatAmount text, in the order's currency
     * @param mixed $everything boolean
     * @param mixed $destination text; absent for the account the payment came from
     * @param mixed $destinationTag text
     * @param mixed $destinationTagRepeat text
     * @param mixed $ownWalletConfirmed boolean
     * @param mixed $reason text
     * @return mixed
     */
    public function preview(
        mixed $orderId = null,
        mixed $sourceHash = null,
        mixed $purpose = null,
        mixed $amount = null,
        mixed $fiatAmount = null,
        mixed $everything = null,
        mixed $destination = null,
        mixed $destinationTag = null,
        mixed $destinationTagRepeat = null,
        mixed $ownWalletConfirmed = null,
        mixed $reason = null
    );

    /**
     * Creates a refund: `{refund, paymentUri}`, or 422 `refund_refused` with the reasons
     *
     * @param mixed $orderId
     * @param mixed $sourceHash
     * @param mixed $purpose
     * @param mixed $amount
     * @param mixed $fiatAmount
     * @param mixed $everything
     * @param mixed $destination
     * @param mixed $destinationTag
     * @param mixed $destinationTagRepeat
     * @param mixed $ownWalletConfirmed
     * @param mixed $reason
     * @return mixed
     */
    public function create(
        mixed $orderId = null,
        mixed $sourceHash = null,
        mixed $purpose = null,
        mixed $amount = null,
        mixed $fiatAmount = null,
        mixed $everything = null,
        mixed $destination = null,
        mixed $destinationTag = null,
        mixed $destinationTagRepeat = null,
        mixed $ownWalletConfirmed = null,
        mixed $reason = null
    );

    /**
     * A refund after a (throttled) look at the ledger: `{refund, paymentUri, sync}`
     *
     * @param string $refundId
     * @return mixed
     */
    public function status(string $refundId);

    /**
     * Withdraws a refund: `{refund, paymentUri, outcome}`, outcome `cancelled`, `executed`,
     * `not_verified` or `conflict`
     *
     * @param string $refundId
     * @return mixed
     */
    public function cancel(string $refundId);

    /**
     * Names the transaction that paid a refund: `{refund, paymentUri}`
     *
     * @param string $refundId
     * @param mixed $hash text
     * @return mixed
     */
    public function attach(string $refundId, mixed $hash = null);
}
