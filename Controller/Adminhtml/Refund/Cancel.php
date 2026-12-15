<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundAction;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Throwable;

/**
 * "Withdraw" on a refund's tile, then back to the order's tab with what came of it
 *
 * The core reads the ledger first and withdraws nothing it could not read to its end (LD-0054); a
 * refund paid meanwhile, also one a stale page still showed as open, is said as paid. POST with the
 * form key only, for whoever may edit orders.
 */
class Cancel extends RefundAction implements HttpPostActionInterface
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
            [$now, $outcome] = $this->input->withdraw($refund);
        } catch (RefundInputException $refusal) {
            $this->messageManager->addErrorMessage(__('The refund no longer exists.'));

            return $this->backToOrder($refund->platformReference);
        } catch (Throwable $error) {
            $this->logFailure('a refund could not be withdrawn', $refund, $error);
            $this->messageManager->addErrorMessage(
                __('Withdrawing the refund failed. Open the order again to see where the refund stands.')
            );

            return $this->backToOrder($refund->platformReference);
        }

        if ($outcome === RefundInput::OUTCOME_CANCELLED) {
            $this->messageManager->addSuccessMessage(__('The refund is withdrawn.'));
        } elseif ($outcome === RefundInput::OUTCOME_EXECUTED) {
            $this->messageManager->addWarningMessage(__('Not withdrawn: the refund was paid in the meantime.'));
        } elseif ($outcome === RefundInput::OUTCOME_NOT_VERIFIED) {
            $this->messageManager->addErrorMessage(__(
                'Not withdrawn: the ledger could not be read to its end, so nobody knows whether the refund '
                . 'was paid. Nothing was withdrawn. Try again in a moment.'
            ));
        } else {
            $this->messageManager->addWarningMessage(__('The refund changed while it was being withdrawn. Try again.'));
        }

        return $this->backToOrder($now->platformReference);
    }
}
