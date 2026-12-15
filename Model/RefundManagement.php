<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Api\RefundManagementInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\User\Model\UserFactory;

/**
 * The REST routes of RefundManagementInterface: checks who asks and what was sent, and leaves the
 * rest to RefundFacade
 *
 * In this order, as each answer depends on the one before: the caller is an admin user (403),
 * what was sent has the right types (400), the order or refund exists (404), the order was paid
 * with LedgerDirect on a chain with refunds (422). Only then is the core asked. The rules are
 * RefundInput's, the same as the admin pages'; this class turns their refusals into HTTP answers.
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
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @var RefundInput
     */
    private RefundInput $input;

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
        $this->refunds = $refunds;
        // Built from the same two services, so the routes take what they took before.
        $this->input = new RefundInput($orderPayments, $refunds);
    }

    /**
     * @inheritdoc
     */
    public function payments(string $orderId): array
    {
        return $this->answer(function () use ($orderId): array {
            $this->userName();
            [, $intent] = $this->input->order($orderId);

            return $this->refunds->payments($intent);
        });
    }

    /**
     * @inheritdoc
     */
    public function refresh(string $orderId): array
    {
        return $this->answer(function () use ($orderId): array {
            $this->userName();
            [, $intent] = $this->input->order($orderId);
            $sync = $this->refunds->refresh($intent);

            return $this->refunds->payments($intent) + ['sync' => $sync];
        });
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
        $sent = get_defined_vars();

        return $this->answer(
            fn (): array => ['preview' => $this->refunds->preview($this->refundRequest($sent))->toArray()]
        );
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
        $sent = get_defined_vars();

        return $this->answer(function () use ($sent): array {
            $request = $this->refundRequest($sent);

            try {
                return $this->present($this->refunds->create($request));
            } catch (RefundRefusedException $refused) {
                throw $this->refused($refused);
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function status(string $refundId): array
    {
        return $this->answer(function () use ($refundId): array {
            $this->userName();
            [$refund, $sync] = $this->refunds->look($this->input->refund($refundId));

            return $this->present($refund) + ['sync' => $sync];
        });
    }

    /**
     * @inheritdoc
     */
    public function cancel(string $refundId): array
    {
        return $this->answer(function () use ($refundId): array {
            $this->userName();
            [$now, $outcome] = $this->input->withdraw($this->input->refund($refundId));

            return $this->present($now) + ['outcome' => $outcome];
        });
    }

    /**
     * @inheritdoc
     */
    public function attach(string $refundId, mixed $hash = null): array
    {
        return $this->answer(function () use ($refundId, $hash): array {
            $this->userName();
            $hash = (string) $this->input->text($hash, 'hash', true);
            $refund = $this->input->refund($refundId);

            try {
                return $this->present($this->refunds->attach($refund, $hash));
            } catch (RefundRefusedException $refused) {
                throw $this->refused($refused);
            }
        });
    }

    /**
     * The core's request from what was sent and what the shop knows
     *
     * @param array $sent the parameters as Magento passed them: see RefundManagementInterface::preview()
     * @return RefundRequest
     * @throws RefundInputException
     */
    private function refundRequest(array $sent): RefundRequest
    {
        // The refund records the name (LD-0092); MagentoRefundRepository would refuse it.
        $createdBy = $this->input->creatorName($this->loadUserName());

        $typed = [
            'sourceHash' => $this->input->text($sent['sourceHash'], 'sourceHash', true),
            'purpose' => $this->input->text($sent['purpose'], 'purpose', true),
            'amount' => $this->input->text($sent['amount'], 'amount'),
            'fiatAmount' => $this->input->text($sent['fiatAmount'], 'fiatAmount'),
            'everything' => $this->input->flag($sent['everything'], 'everything'),
            'destination' => $this->input->text($sent['destination'], 'destination'),
            'destinationTag' => $this->input->text($sent['destinationTag'], 'destinationTag'),
            'destinationTagRepeat' => $this->input->text($sent['destinationTagRepeat'], 'destinationTagRepeat'),
            'ownWalletConfirmed' => $this->input->flag($sent['ownWalletConfirmed'], 'ownWalletConfirmed'),
            'reason' => $this->input->text($sent['reason'], 'reason'),
        ];
        $this->input->purpose($typed['purpose'], 'purpose');
        $orderId = $this->input->orderId($sent['orderId'], 'orderId');

        [$order, $intent] = $this->input->order($orderId);

        return $this->refunds->request($order, $intent, $createdBy, $typed);
    }

    /**
     * The login name of the admin user who asks, as a refund records it
     *
     * @return string
     * @throws RefundInputException USER_REQUIRED for anybody but an admin user
     */
    private function userName(): string
    {
        return $this->input->userName($this->loadUserName());
    }

    /**
     * The name of the admin user behind the token, as stored
     *
     * @return string|null
     * @throws RefundInputException USER_REQUIRED for anybody but an admin user
     */
    private function loadUserName(): ?string
    {
        $userId = (int) $this->userContext->getUserId();

        if ((int) $this->userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN || $userId <= 0) {
            throw new RefundInputException(RefundInputException::USER_REQUIRED);
        }

        return $this->userFactory->create()->load($userId)->getUserName();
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
     * What a route answers, with RefundInput's refusals as HTTP answers
     *
     * 403 for who asks, 400 `invalid_request` with the field for what was sent, 404 for an order
     * or a refund that is not there, 422 for an order that cannot be refunded.
     *
     * @param callable $route
     * @return array
     * @throws WebapiException
     */
    private function answer(callable $route): array
    {
        try {
            return $route();
        } catch (RefundInputException $refusal) {
            $word = $refusal->word();

            throw match ($word) {
                RefundInputException::INVALID_REQUEST => $this->error(
                    $word,
                    WebapiException::HTTP_BAD_REQUEST,
                    ['field' => (string) $refusal->field()]
                ),
                RefundInputException::USER_NAME_UNSUPPORTED => $this->error(
                    $word,
                    WebapiException::HTTP_FORBIDDEN,
                    [],
                    'The user name has characters the refund record cannot hold.'
                ),
                RefundInputException::USER_REQUIRED => $this->error($word, WebapiException::HTTP_FORBIDDEN),
                RefundInputException::ORDER_NOT_FOUND,
                RefundInputException::REFUND_NOT_FOUND => $this->error($word, WebapiException::HTTP_NOT_FOUND),
                default => $this->error($word, 422),
            };
        }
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
