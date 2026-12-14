<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Api\RefundManagementInterface;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use InvalidArgumentException;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\User\Model\UserFactory;

/**
 * The REST routes of RefundManagementInterface: checks who asks and what was sent, and leaves the
 * rest to RefundFacade
 *
 * In this order, as each answer depends on the one before: the caller is an admin user (403),
 * what was sent has the right types (400), the order or refund exists (404), the order was paid
 * with LedgerDirect on a chain with refunds (422). Only then is the core asked.
 */
class RefundManagement implements RefundManagementInterface
{
    /**
     * @var UserContextInterface
     */
    private UserContextInterface $userContext;

    /**
     * @var UserFactory
     */
    private UserFactory $userFactory;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

    /**
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @param UserContextInterface $userContext
     * @param UserFactory $userFactory
     * @param OrderPaymentService $orderPayments
     * @param RefundFacade $refunds
     */
    public function __construct(
        UserContextInterface $userContext,
        UserFactory $userFactory,
        OrderPaymentService $orderPayments,
        RefundFacade $refunds
    ) {
        $this->userContext = $userContext;
        $this->userFactory = $userFactory;
        $this->orderPayments = $orderPayments;
        $this->refunds = $refunds;
    }

    /**
     * @inheritdoc
     */
    public function payments(string $orderId): array
    {
        $this->userName();
        [, $intent] = $this->order($orderId, false);

        return $this->refunds->payments($intent);
    }

    /**
     * @inheritdoc
     */
    public function refresh(string $orderId): array
    {
        $this->userName();
        [, $intent] = $this->order($orderId, false);
        $sync = $this->refunds->refresh($intent);

        return $this->refunds->payments($intent) + ['sync' => $sync];
    }

    /**
     * @inheritdoc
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
    ): array {
        $request = $this->refundRequest(
            $orderId,
            $sourceHash,
            $purpose,
            $amount,
            $fiatAmount,
            $everything,
            $destination,
            $destinationTag,
            $destinationTagRepeat,
            $ownWalletConfirmed,
            $reason
        );

        return ['preview' => $this->refunds->preview($request)->toArray()];
    }

    /**
     * @inheritdoc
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
    ): array {
        $request = $this->refundRequest(
            $orderId,
            $sourceHash,
            $purpose,
            $amount,
            $fiatAmount,
            $everything,
            $destination,
            $destinationTag,
            $destinationTagRepeat,
            $ownWalletConfirmed,
            $reason
        );

        try {
            return $this->present($this->refunds->create($request));
        } catch (RefundRefusedException $refused) {
            throw $this->refused($refused);
        }
    }

    /**
     * @inheritdoc
     */
    public function status(string $refundId): array
    {
        $this->userName();
        [$refund, $sync] = $this->refunds->look($this->refund($refundId));

        return $this->present($refund) + ['sync' => $sync];
    }

    /**
     * @inheritdoc
     */
    public function cancel(string $refundId): array
    {
        $this->userName();
        $cancellation = $this->refunds->cancel($this->refund($refundId));
        // Read again: what the core answered with was made before took() saw the look.
        $now = $cancellation->refund === null ? null : ($this->refunds->find($refundId) ?? $cancellation->refund);

        if ($now === null) {
            throw $this->error('refund_not_found', WebapiException::HTTP_NOT_FOUND);
        }

        $outcome = match (true) {
            $now->isCancelled() => 'cancelled',
            $now->isExecuted() => 'executed',
            $cancellation->couldNotVerify() => 'not_verified',
            default => 'conflict',
        };

        return $this->present($now) + ['outcome' => $outcome];
    }

    /**
     * @inheritdoc
     */
    public function attach(string $refundId, mixed $hash = null): array
    {
        $this->userName();
        $hash = (string) $this->text($hash, 'hash', true);
        $refund = $this->refund($refundId);

        try {
            return $this->present($this->refunds->attach($refund, $hash));
        } catch (RefundRefusedException $refused) {
            throw $this->refused($refused);
        }
    }

    /**
     * The core's request from what was sent and what the shop knows
     *
     * The parameters as Magento passed them: see RefundManagementInterface::preview()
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
     * @return RefundRequest
     * @throws WebapiException 403 `user_name_unsupported` for an admin user whose name has a
     *     character outside the Basic Multilingual Plane, as the refund records it
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    private function refundRequest(
        mixed $orderId,
        mixed $sourceHash,
        mixed $purpose,
        mixed $amount,
        mixed $fiatAmount,
        mixed $everything,
        mixed $destination,
        mixed $destinationTag,
        mixed $destinationTagRepeat,
        mixed $ownWalletConfirmed,
        mixed $reason
    ): RefundRequest {
        $createdBy = $this->userName();
        // The refund records the name (LD-0092); MagentoRefundRepository would refuse it.
        if (!$this->storable($createdBy)) {
            throw $this->error(
                'user_name_unsupported',
                WebapiException::HTTP_FORBIDDEN,
                [],
                'The user name has characters the refund record cannot hold.'
            );
        }

        $typed = [
            'sourceHash' => $this->text($sourceHash, 'sourceHash', true),
            'purpose' => $this->text($purpose, 'purpose', true),
            'amount' => $this->text($amount, 'amount'),
            'fiatAmount' => $this->text($fiatAmount, 'fiatAmount'),
            'everything' => $this->flag($everything, 'everything'),
            'destination' => $this->text($destination, 'destination'),
            'destinationTag' => $this->text($destinationTag, 'destinationTag'),
            'destinationTagRepeat' => $this->text($destinationTagRepeat, 'destinationTagRepeat'),
            'ownWalletConfirmed' => $this->flag($ownWalletConfirmed, 'ownWalletConfirmed'),
            'reason' => $this->text($reason, 'reason'),
        ];

        if (!in_array($typed['purpose'], Refund::PURPOSES, true)) {
            throw $this->invalid('purpose');
        }

        if (is_int($orderId) && $orderId > 0) {
            $orderId = (string) $orderId;
        }
        if (!is_string($orderId) || preg_match('/^[1-9]\d{0,9}\z/', $orderId) !== 1) {
            throw $this->invalid('orderId');
        }

        [$order, $intent] = $this->order($orderId, true);

        return $this->refunds->request($order, $intent, $createdBy, $typed);
    }

    /**
     * The login name of the admin user who asks, as a refund records it
     *
     * @return string
     * @throws WebapiException 403 `user_required` for anybody but an admin user
     */
    private function userName(): string
    {
        $userId = (int) $this->userContext->getUserId();

        if ((int) $this->userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN || $userId <= 0) {
            throw $this->error('user_required', WebapiException::HTTP_FORBIDDEN);
        }

        $name = trim((string) $this->userFactory->create()->load($userId)->getUserName());

        if ($name === '') {
            throw $this->error('user_required', WebapiException::HTTP_FORBIDDEN);
        }

        return mb_strcut($name, 0, Refund::MAX_CREATED_BY_LENGTH, 'UTF-8');
    }

    /**
     * The order and its payment record, on a chain with refunds
     *
     * @param string $orderId
     * @param bool $fromBody whether the id was checked already (the body) or is the path's
     * @return array{0: OrderInterface, 1: PaymentIntent}
     * @throws WebapiException
     */
    private function order(string $orderId, bool $fromBody): array
    {
        if (!$fromBody && preg_match('/^[1-9]\d{0,9}\z/', $orderId) !== 1) {
            throw $this->error('order_not_found', WebapiException::HTTP_NOT_FOUND);
        }

        try {
            $order = $this->orderPayments->getOrderById((int) $orderId);
        } catch (NoSuchEntityException $exception) {
            throw $this->error('order_not_found', WebapiException::HTTP_NOT_FOUND);
        }

        try {
            $intent = $this->orderPayments->readPaymentIntent($order);
        } catch (InvalidArgumentException $exception) {
            throw $this->error('unreadable_payment_record', 422);
        }

        if ($intent === null) {
            throw $this->error('no_payment_record', 422);
        }

        if (!$this->refunds->hasRefunds($intent->chain)) {
            throw $this->error('refunds_not_supported', 422);
        }

        return [$order, $intent];
    }

    /**
     * The refund with this id: 32 hex digits in lower case, looked up as given
     *
     * @param string $refundId
     * @return Refund
     * @throws WebapiException 404 `refund_not_found`
     */
    private function refund(string $refundId): Refund
    {
        $refund = preg_match('/^[0-9a-f]{32}\z/', $refundId) === 1 ? $this->refunds->find($refundId) : null;

        if ($refund === null) {
            throw $this->error('refund_not_found', WebapiException::HTTP_NOT_FOUND);
        }

        return $refund;
    }

    /**
     * A refund as every route answers it
     *
     * @param Refund $refund
     * @return array{refund: array<string, mixed>, paymentUri: string|null}
     */
    private function present(Refund $refund): array
    {
        return [
            // The core's status payload of a refund, the same in every plugin.
            'refund' => $refund->toArray(),
            // What the merchant's wallet opens and a QR code encodes; null once the refund is closed.
            'paymentUri' => $this->refunds->paymentUri($refund),
        ];
    }

    /**
     * A typed value: JSON text, or nothing; text of only blanks counts as nothing
     *
     * @param mixed $value
     * @param string $field
     * @param bool $required
     * @return string|null
     * @throws WebapiException 400 `invalid_request` for a number, a boolean, a list, text with a
     *     character outside the Basic Multilingual Plane, or nothing where something is required
     */
    private function text(mixed $value, string $field, bool $required = false): ?string
    {
        if ($value !== null && (!is_string($value) || !$this->storable($value))) {
            throw $this->invalid($field);
        }

        if ($value === null || trim($value) === '') {
            if ($required) {
                throw $this->invalid($field);
            }

            return null;
        }

        return $value;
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

    /**
     * A confirmation: a JSON boolean, false when absent
     *
     * @param mixed $value
     * @param string $field
     * @return bool
     * @throws WebapiException 400 `invalid_request` for anything else, "true" and 1 included
     */
    private function flag(mixed $value, string $field): bool
    {
        if ($value === null) {
            return false;
        }

        if (!is_bool($value)) {
            throw $this->invalid($field);
        }

        return $value;
    }

    /**
     * 400 `invalid_request`, naming the field
     *
     * @param string $field
     * @return WebapiException
     */
    private function invalid(string $field): WebapiException
    {
        return $this->error('invalid_request', WebapiException::HTTP_BAD_REQUEST, ['field' => $field]);
    }

    /**
     * 422 `refund_refused`, with the core's reasons
     *
     * @param RefundRefusedException $refused
     * @return WebapiException
     */
    private function refused(RefundRefusedException $refused): WebapiException
    {
        return $this->error('refund_refused', 422, [
            'notices' => array_map(fn (RefundNotice $notice): array => $notice->toArray(), $refused->notices),
        ]);
    }

    /**
     * An error whose word is `parameters.error`, the rest beside it
     *
     * The message is the word, which a program reads, unless a short English sentence is given
     * for what a person has to change. Neither is translated.
     *
     * @param string $word
     * @param int $httpCode
     * @param array $more
     * @param string|null $message
     * @return WebapiException
     */
    private function error(string $word, int $httpCode, array $more = [], ?string $message = null): WebapiException
    {
        return new WebapiException(new Phrase($message ?? $word), 0, $httpCode, ['error' => $word] + $more);
    }
}
