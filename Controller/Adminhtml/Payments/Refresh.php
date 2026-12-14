<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Payments;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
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
 * "Refresh" in the order's LedgerDirect tab: a throttled sync of the order's receiving account,
 * then back to the tab with a message that says how it went (LD-0054)
 *
 * POST with the form key only; Magento refuses anything else before this runs. Whoever may view
 * orders may refresh: the sync fetches what the ledger has, and a payment it stores settles a
 * waiting order with the next run of the scheduled task, as it would without the button.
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
                __('The receiving account was read from the ledger moments ago. The list shows what was found then.')
            );
        } else {
            $this->messageManager->addWarningMessage(
                __('The ledger could not be reached. The list may not be up to date.')
            );
        }
    }
}
