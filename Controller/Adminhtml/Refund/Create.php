<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundPageAction;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Throwable;

/**
 * "Create payment request": the refund from the reviewed values
 *
 * The same checks as the review, and the core runs its own again: a request the review would have
 * refused is refused here. Created, it leads to the order's tab, where the request waits to be
 * signed; refused, back to the form with what was typed; the same refund again, to the tab.
 */
class Create extends RefundPageAction implements HttpPostActionInterface
{
    /**
     * @inheritDoc
     */
    public function execute(): ResultInterface
    {
        $creator = $this->creator($this->posted('order_id'));
        if (!is_string($creator)) {
            return $creator;
        }

        $found = $this->payment($this->posted('order_id'), $this->posted('source'));
        if (!is_array($found)) {
            return $found;
        }

        $view = $found['view'];
        $form = $this->form->read($this->postedForm());
        foreach ($form['problems'] as $problem) {
            $this->messageManager->addErrorMessage($problem);
        }

        if ($form['problems'] === []) {
            try {
                $refund = $this->refunds->create($this->request($found, $creator, $form));
                $this->messageManager->addSuccessMessage(
                    __('The refund is created. Sign its payment request in the wallet of your receiving account.')
                );

                return $this->backToOrder($refund->platformReference);
            } catch (RefundRefusedException $refused) {
                if ($refused->has(RefundNotice::DUPLICATE_OPEN_REFUND)) {
                    $this->messageManager->addNoticeMessage($this->notices->text(RefundNotice::DUPLICATE_OPEN_REFUND));

                    return $this->backToOrder($view['orderId']);
                }
                $this->tellRefusal($refused);
            } catch (Throwable $error) {
                $this->logger->error('LedgerDirect: a refund could not be created', [
                    'order' => $view['orderId'],
                    'exception' => $error->getMessage(),
                ]);
                $this->messageManager->addErrorMessage(__('The refund could not be created. Try again in a moment.'));
            }
        }

        $this->draft->keep($view['orderId'], $view['payment']['hash'], $form['values']);

        return $this->toForm($view);
    }
}
