<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Payments;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * "Refresh" in the order's LedgerDirect tab: a throttled sync of the order's receiving account and
 * a look at each of the order's open refunds, then back to the tab with messages that say how it
 * went (LD-0054)
 *
 * POST with the form key only; Magento refuses anything else before this runs. Whoever may view
 * orders may refresh: the sync fetches what the ledger has, and a payment it stores settles a
 * waiting order with the next run of the scheduled task, as it would without the button. A refund
 * stays open until a look finds its payment, so without the looks a refund the merchant has paid
 * would still offer its request to sign; reading a refund may include a look (LD-0092), and what a
 * look finds goes the way of every look (RefundFacade::took()).
 */
class Refresh extends Action implements HttpPostActionInterface
{
    /**
     * @see ReceivedPayments::RESOURCE
     */
    public const ADMIN_RESOURCE = 'Magento_Sales::actions_view';

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

    /**
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param Context $context
     * @param OrderPaymentService $orderPayments
     * @param RefundFacade $refunds
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        OrderPaymentService $orderPayments,
        RefundFacade $refunds,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->orderPayments = $orderPayments;
        $this->refunds = $refunds;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $order = $this->order($this->getRequest()->getParam('order_id'));

        if ($order === null) {
            $this->messageManager->addErrorMessage(__('This order no longer exists.'));

            return $redirect->setPath('sales/order/');
        }

        $redirect->setPath('sales/order/view', [
            'order_id' => (int) $order->getEntityId(),
            'active_tab' => ReceivedPayments::TAB,
        ]);

        try {
            $intent = $this->orderPayments->readPaymentIntent($order);
        } catch (Throwable $error) {
            $this->messageManager->addErrorMessage(__('The payment record of this order cannot be read.'));

            return $redirect;
        }

        if ($intent === null) {
            $this->messageManager->addErrorMessage(__('This order has no LedgerDirect payment record yet.'));
        } elseif (!$this->refunds->hasRefunds($intent->chain)) {
            $this->messageManager->addErrorMessage(__('Payments on %1 cannot be paid back here.', $intent->chain));
        } else {
            $this->tell($this->sync($intent));
            $this->tellLooks($this->lookAtOpenRefunds($intent));
        }

        return $redirect;
    }

    /**
     * The order with this id, or null for one that is not there or no id
     *
     * @param mixed $id
     * @return OrderInterface|null
     */
    private function order(mixed $id): ?OrderInterface
    {
        if (!is_string($id) || preg_match('/^[1-9]\d{0,9}\z/', $id) !== 1) {
            return null;
        }

        try {
            return $this->orderPayments->getOrderById((int) $id);
        } catch (NoSuchEntityException $error) {
            return null;
        }
    }

    /**
     * The sync, SYNC_FAILED for one that threw
     *
     * @param PaymentIntent $intent
     * @return string
     */
    private function sync(PaymentIntent $intent): string
    {
        try {
            return $this->refunds->refresh($intent);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the receiving account of an order could not be refreshed', [
                'chain' => $intent->chain,
                'destination_account' => $intent->destinationAccount,
                'network' => $intent->network,
                'exception' => $error->getMessage(),
            ]);

            return OrderPaymentService::SYNC_FAILED;
        }
    }

    /**
     * A look at each refund of the order that awaits its payment
     *
     * A look that fails is logged and counted, and the others still run. The answer counts the
     * refunds found paid and the looks that read the ledger, were throttled or failed.
     *
     * @param PaymentIntent $intent
     * @return array|null `{found, read, throttled, failed}`; null without an open refund
     */
    private function lookAtOpenRefunds(PaymentIntent $intent): ?array
    {
        $ids = $this->openRefunds($intent);
        if ($ids === []) {
            return null;
        }

        $looks = ['found' => 0, 'read' => 0, 'throttled' => 0, 'failed' => 0];
        foreach ($ids as $id) {
            try {
                $refund = $this->refunds->find($id);
                if ($refund === null) {
                    continue;
                }
                [$after, $sync] = $this->refunds->look($refund);
            } catch (Throwable $error) {
                $this->logger->error('LedgerDirect: an open refund could not be looked for on the ledger', [
                    'refund' => $id,
                    'chain' => $intent->chain,
                    'exception' => $error->getMessage(),
                ]);
                $looks['failed']++;
                continue;
            }

            if ($after->isExecuted()) {
                $looks['found']++;
            }
            $looks[match ($sync) {
                OrderPaymentService::SYNC_DONE => 'read',
                OrderPaymentService::SYNC_THROTTLED => 'throttled',
                default => 'failed',
            }]++;
        }

        return $looks;
    }

    /**
     * The ids of the order's refunds that await their payment, as the local tables have them
     *
     * @param PaymentIntent $intent
     * @return string[]
     */
    private function openRefunds(PaymentIntent $intent): array
    {
        try {
            $payments = $this->refunds->payments($intent)['payments'] ?? [];
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refunds of an order could not be read for a look', [
                'chain' => $intent->chain,
                'exception' => $error->getMessage(),
            ]);

            return [];
        }

        $ids = [];
        foreach ($payments as $payment) {
            foreach ($payment['refunds']['requests'] ?? [] as $request) {
                if ($request['refund']['status'] === Refund::STATUS_AWAITING_EXECUTION) {
                    $ids[] = (string) $request['refund']['id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The message for what the looks found
     *
     * Refunds now paid, a look that failed, nothing new, or nothing asked because the paying
     * account was asked moments ago.
     *
     * @param array|null $looks as lookAtOpenRefunds() counts them
     * @return void
     */
    private function tellLooks(?array $looks): void
    {
        if ($looks === null) {
            return;
        }

        if ($looks['found'] > 0) {
            $this->messageManager->addSuccessMessage(__(
                'Refunds of this order found paid on the ledger: %1. They no longer offer a payment request.',
                $looks['found']
            ));
        }

        if ($looks['failed'] > 0) {
            $this->messageManager->addWarningMessage(__(
                'The open refunds could not all be looked for on the ledger. '
                . 'A refund paid already may still offer its payment request.'
            ));
        } elseif ($looks['found'] === 0 && $looks['read'] > 0) {
            $this->messageManager->addNoticeMessage(
                __('No open refund of this order has been paid on the ledger yet.')
            );
        } elseif ($looks['found'] === 0) {
            $this->messageManager->addNoticeMessage(
                __('The open refunds were looked for moments ago. Try again in a moment.')
            );
        }
    }

    /**
     * The message for how the sync went: synced, throttled or failed
     *
     * @param string $sync
     * @return void
     */
    private function tell(string $sync): void
    {
        if ($sync === OrderPaymentService::SYNC_DONE) {
            $this->messageManager->addSuccessMessage(__('The receiving account was read from the ledger.'));
        } elseif ($sync === OrderPaymentService::SYNC_THROTTLED) {
            $this->messageManager->addNoticeMessage(
                __('The receiving account was asked moments ago. Try again in a moment.')
            );
        } else {
            $this->messageManager->addWarningMessage(
                __('The ledger could not be reached. The list may not be up to date.')
            );
        }
    }
}
