<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundPageAction;
use Hardcastle\LedgerDirect\Model\RefundForm;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultInterface;

/**
 * "Pay back a payment": the order, the payment and the form, with nothing chosen in advance
 *
 * Opened from the payment's "Refund" in the order's LedgerDirect tab (`order_id`, `source` = the
 * payment's hash). The form shows what was typed only on the way back from the review ("Change",
 * which posts here) or from a refused "Create"; it reads the local tables and asks no node.
 */
class NewAction extends RefundPageAction implements HttpGetActionInterface, HttpPostActionInterface
{
    /**
     * @inheritDoc
     */
    public function execute(): ResultInterface
    {
        $request = $this->getRequest();
        $found = $this->payment($request->getParam('order_id'), $request->getParam('source'));
        if (!is_array($found)) {
            return $found;
        }

        $view = $found['view'];
        if ($request instanceof HttpRequest && $request->isPost()) {
            $values = $this->form->read($this->postedForm())['values'];
            $this->draft->keep($view['orderId'], $view['payment']['hash'], $values);

            return $this->toForm($view);
        }

        // Read once, whatever the page then shows: a later visit starts with nothing chosen.
        $values = $this->draft->take($view['orderId'], $view['payment']['hash'])
            + array_fill_keys(RefundForm::FIELDS, '');
        if ($view['payment']['refunds']['limits'] === []) {
            $this->messageManager->addNoticeMessage(__('Nothing can be paid back from this payment now.'));

            return $this->backToOrder($view['orderId']);
        }

        return $this->page($view + [
            'values' => $values,
            'problems' => [],
            'preview' => null,
        ]);
    }
}
