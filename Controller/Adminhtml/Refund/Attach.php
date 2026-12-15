<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundAction;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Throwable;

/**
 * "Name the transaction" on a refund's tile: the merchant names the transaction that paid the
 * refund, as typed; the core checks it on the ledger, and an accepted one is booked at once (LD-0094)
 *
 * POST with the form key only, for whoever may edit orders.
 */
class Attach extends RefundAction implements HttpPostActionInterface
{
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
            $hash = (string) $this->input->text($this->posted('hash'), 'hash', true);
        } catch (RefundInputException $refusal) {
            $this->messageManager->addErrorMessage(__('Enter the hash of the transaction that paid the refund.'));

            return $this->backToOrder($refund->platformReference);
        }

        try {
            $after = $this->refunds->attach($refund, $hash);
        } catch (RefundRefusedException $refused) {
            $this->tellRefusal($refused);

            return $this->backToOrder($refund->platformReference);
        } catch (Throwable $error) {
            $this->logFailure('a transaction could not be assigned to a refund', $refund, $error);
            $this->messageManager->addErrorMessage(__('The transaction could not be assigned. Try again in a moment.'));

            return $this->backToOrder($refund->platformReference);
        }

        if ($after->isBooked()) {
            $this->messageManager->addSuccessMessage(
                __('The transaction is assigned. The refund is paid back and recorded on the order.')
            );
        } else {
            $this->messageManager->addSuccessMessage(__('The transaction is assigned. The refund is paid back.'));
            $this->messageManager->addWarningMessage(__('Paid back, not yet recorded on the order.'));
        }

        return $this->backToOrder($after->platformReference);
    }
}
