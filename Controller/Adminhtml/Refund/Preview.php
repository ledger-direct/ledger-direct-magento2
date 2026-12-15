<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundPageAction;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Throwable;

/**
 * The review: what the core would create from the form, and what stands in its way
 *
 * Checks the input as "Create" does, asks the core for its preview and stores nothing. The review
 * carries the checked values on to "Create" and back to the form ("Change").
 */
class Preview extends RefundPageAction implements HttpPostActionInterface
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

        $form = $this->form->read($this->postedForm());
        $preview = null;
        if ($form['problems'] === []) {
            try {
                $preview = $this->refunds->preview($this->request($found, $creator, $form));
            } catch (Throwable $error) {
                $this->logger->error('LedgerDirect: a refund could not be checked', [
                    'order' => $found['view']['orderId'],
                    'exception' => $error->getMessage(),
                ]);
                $form['problems'][] = __('The refund could not be checked. Try again in a moment.');
            }
        }

        return $this->page($found['view'] + [
            'values' => $form['values'],
            'problems' => $form['problems'],
            'preview' => $preview,
            'creator' => $creator,
        ]);
    }
}
