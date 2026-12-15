<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundAction;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Throwable;

/**
 * "Look for the payment" on a refund's tile: a throttled look at the paying account, then back to
 * the order's tab with what the look found
 *
 * Whoever may view orders may look (LD-0092); what the look finds is booked and reported like every
 * other look (RefundFacade::took()). POST with the form key only.
 */
class Look extends RefundAction implements HttpPostActionInterface
{
    /**
     * Whoever may view orders
     */
    public const ADMIN_RESOURCE = 'Magento_Sales::actions_view';

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $refund = $this->postedRefund();
        if ($refund === null) {
            return $this->backToOrder(null);
        }

        try {
            [$after, $sync] = $this->refunds->look($refund);
        } catch (Throwable $error) {
            $this->logFailure('a refund could not be looked for on the ledger', $refund, $error);
            $this->messageManager->addErrorMessage(
                __('The refund could not be looked for on the ledger. Try again in a moment.')
            );

            return $this->backToOrder($refund->platformReference);
        }

        $status = $this->presenter->status($after->status);
        if ($sync === OrderPaymentService::SYNC_DONE) {
            $this->messageManager->addSuccessMessage(__('The ledger was read. The refund: %1.', $status));
        } elseif ($sync === OrderPaymentService::SYNC_THROTTLED) {
            $this->messageManager->addNoticeMessage(__(
                'The paying account was asked moments ago. The refund as stored: %1. Try again in a moment.',
                $status
            ));
        } else {
            $this->messageManager->addWarningMessage(__(
                'The ledger could not be read to its end. The refund may have been paid without this '
                . 'showing it yet. The refund as stored: %1.',
                $status
            ));
        }

        return $this->backToOrder($after->platformReference);
    }
}
