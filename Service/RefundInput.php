<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use InvalidArgumentException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * What may reach a refund: the same rules for the REST routes (Model\RefundManagement) and the
 * admin pages (Controller\Adminhtml\Refund)
 *
 * - **Typed values are text as typed** (LD-0092): anything else is refused, never cast, and so is
 *   text the refund record cannot hold (LD-0103). Text of only blanks is nothing.
 * - **The user who asks** is named in the refund: trimmed and cut to what the record holds.
 * - **An order is refunded through its payment record**, on a chain with refunds; a refund is
 *   looked up by its id exactly as given.
 * - **A withdrawal says what the refund is afterwards** (LD-0054, LD-0092): never withdrawn where
 *   the core did not withdraw it.
 *
 * Every refusal is a RefundInputException with its word.
 */
class RefundInput
{
    public const OUTCOME_CANCELLED = 'cancelled';
    public const OUTCOME_EXECUTED = 'executed';
    public const OUTCOME_NOT_VERIFIED = 'not_verified';
    public const OUTCOME_CONFLICT = 'conflict';

    /**
     * An order's entity id as decimal text
     */
    private const ORDER_ID = '/^[1-9]\d{0,9}\z/';

    /**
     * A refund's id: 32 hex digits in lower case (the table's collation would match upper case too)
     */
    private const REFUND_ID = '/^[0-9a-f]{32}\z/';

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

    /**
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @param OrderPaymentService $orderPayments
     * @param RefundFacade $refunds
     */
    public function __construct(OrderPaymentService $orderPayments, RefundFacade $refunds)
    {
        $this->orderPayments = $orderPayments;
        $this->refunds = $refunds;
    }

    /**
     * A typed value: text, or null for nothing
     *
     * @param mixed $value
     * @param string $field
     * @param bool $required
     * @return string|null
     * @throws RefundInputException INVALID_REQUEST for a number, a boolean, a list, text the record
     *     cannot hold, or nothing where something is required
     */
    public function text(mixed $value, string $field, bool $required = false): ?string
    {
        if ($value !== null && (!is_string($value) || !$this->storable($value))) {
            throw new RefundInputException(RefundInputException::INVALID_REQUEST, $field);
        }

        if ($value === null || trim($value) === '') {
            if ($required) {
                throw new RefundInputException(RefundInputException::INVALID_REQUEST, $field);
            }

            return null;
        }

        return $value;
    }

    /**
     * A confirmation: a boolean, false when absent
     *
     * @param mixed $value
     * @param string $field
     * @return bool
     * @throws RefundInputException INVALID_REQUEST for anything else, "true" and 1 included
     */
    public function flag(mixed $value, string $field): bool
    {
        if ($value !== null && !is_bool($value)) {
            throw new RefundInputException(RefundInputException::INVALID_REQUEST, $field);
        }

        return $value === true;
    }

    /**
     * What a refund is for: one of Refund::PURPOSES exactly
     *
     * @param mixed $value
     * @param string $field
     * @return string
     * @throws RefundInputException INVALID_REQUEST for anything else
     */
    public function purpose(mixed $value, string $field): string
    {
        if (!in_array($value, Refund::PURPOSES, true)) {
            throw new RefundInputException(RefundInputException::INVALID_REQUEST, $field);
        }

        return $value;
    }

    /**
     * An order's entity id that was typed or sent: a positive integer or its decimal text
     *
     * @param mixed $value
     * @param string $field
     * @return string the decimal text
     * @throws RefundInputException INVALID_REQUEST for anything else
     */
    public function orderId(mixed $value, string $field): string
    {
        if (is_int($value) && $value > 0) {
            $value = (string) $value;
        }

        if (!is_string($value) || preg_match(self::ORDER_ID, $value) !== 1) {
            throw new RefundInputException(RefundInputException::INVALID_REQUEST, $field);
        }

        return $value;
    }

    /**
     * The login name of the user who asks, as a refund records it
     *
     * @param mixed $name
     * @return string trimmed, cut to Refund::MAX_CREATED_BY_LENGTH bytes
     * @throws RefundInputException USER_REQUIRED without a name
     */
    public function userName(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';

        if ($name === '') {
            throw new RefundInputException(RefundInputException::USER_REQUIRED);
        }

        return mb_strcut($name, 0, Refund::MAX_CREATED_BY_LENGTH, 'UTF-8');
    }

    /**
     * The user name a new refund records, for preview and create
     *
     * The other routes stay open to a name the record cannot hold (LD-0103).
     *
     * @param mixed $name
     * @return string
     * @throws RefundInputException USER_REQUIRED, or USER_NAME_UNSUPPORTED for a name with a
     *     character outside the Basic Multilingual Plane
     */
    public function creatorName(mixed $name): string
    {
        $name = $this->userName($name);

        if (!$this->storable($name)) {
            throw new RefundInputException(RefundInputException::USER_NAME_UNSUPPORTED);
        }

        return $name;
    }

    /**
     * The order and its payment record, on a chain with refunds
     *
     * @param mixed $orderId the order's entity id as decimal text
     * @return array{0: OrderInterface, 1: PaymentIntent}
     * @throws RefundInputException ORDER_NOT_FOUND, UNREADABLE_PAYMENT_RECORD, NO_PAYMENT_RECORD or
     *     REFUNDS_NOT_SUPPORTED
     */
    public function order(mixed $orderId): array
    {
        if (!is_string($orderId) || preg_match(self::ORDER_ID, $orderId) !== 1) {
            throw new RefundInputException(RefundInputException::ORDER_NOT_FOUND);
        }

        try {
            $order = $this->orderPayments->getOrderById((int) $orderId);
        } catch (NoSuchEntityException $exception) {
            throw new RefundInputException(RefundInputException::ORDER_NOT_FOUND);
        }

        try {
            $intent = $this->orderPayments->readPaymentIntent($order);
        } catch (InvalidArgumentException $exception) {
            throw new RefundInputException(RefundInputException::UNREADABLE_PAYMENT_RECORD);
        }

        if ($intent === null) {
            throw new RefundInputException(RefundInputException::NO_PAYMENT_RECORD);
        }

        if (!$this->refunds->hasRefunds($intent->chain)) {
            throw new RefundInputException(RefundInputException::REFUNDS_NOT_SUPPORTED);
        }

        return [$order, $intent];
    }

    /**
     * The refund with this id, looked up only as 32 hex digits in lower case
     *
     * @param mixed $id
     * @return Refund
     * @throws RefundInputException REFUND_NOT_FOUND
     */
    public function refund(mixed $id): Refund
    {
        $refund = is_string($id) && preg_match(self::REFUND_ID, $id) === 1 ? $this->refunds->find($id) : null;

        if ($refund === null) {
            throw new RefundInputException(RefundInputException::REFUND_NOT_FOUND);
        }

        return $refund;
    }

    /**
     * Withdraws the refund, and what came of it
     *
     * @param Refund $refund
     * @return array{0: Refund, 1: string} the refund as it is now, and one of the OUTCOME_* words:
     *     not_verified where the ledger could not be read to its end, so nothing was withdrawn
     * @throws RefundInputException REFUND_NOT_FOUND when it is gone
     */
    public function withdraw(Refund $refund): array
    {
        $cancellation = $this->refunds->cancel($refund);
        // Read again: what the core answered with was made before took() saw the look.
        $now = $cancellation->refund === null ? null : ($this->refunds->find($refund->id) ?? $cancellation->refund);

        if ($now === null) {
            throw new RefundInputException(RefundInputException::REFUND_NOT_FOUND);
        }

        $outcome = match (true) {
            $now->isCancelled() => self::OUTCOME_CANCELLED,
            $now->isExecuted() => self::OUTCOME_EXECUTED,
            $cancellation->couldNotVerify() => self::OUTCOME_NOT_VERIFIED,
            default => self::OUTCOME_CONFLICT,
        };

        return [$now, $outcome];
    }

    /**
     * Whether text can be stored as it is: UTF-8 of the Basic Multilingual Plane
     *
     * A shop that connects with `SET NAMES utf8` (Magento 2.4.7, or an env.php that still says so)
     * would store a `?` for an emoji; the refund repository refuses it on every release, so it is
     * refused here before the core is asked.
     *
     * @param string $text
     * @return bool
     */
    private function storable(string $text): bool
    {
        return preg_match('/^[\x{0}-\x{FFFF}]*\z/u', $text) === 1;
    }
}
