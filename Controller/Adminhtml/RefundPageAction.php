<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml;

use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Model\RefundDraft;
use Hardcastle\LedgerDirect\Model\RefundForm;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Result\Page;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the pages "Pay back a payment" share (refund/new, refund/preview, refund/create): the order
 * and the payment they are about, the form, the user who asks, and the page itself
 *
 * Only whoever may edit orders opens them (LD-0050).
 */
abstract class RefundPageAction extends RefundAction
{
    /**
     * The block the pages' layouts name
     */
    public const BLOCK = 'ledger_direct.refund';

    /**
     * @var RefundForm
     */
    protected RefundForm $form;

    /**
     * @var RefundDraft
     */
    protected RefundDraft $draft;

    /**
     * @param Context $context
     * @param RefundInput $input
     * @param RefundFacade $refunds
     * @param RefundNoticeText $notices
     * @param Presenter $presenter
     * @param LoggerInterface $logger
     * @param RefundForm $form
     * @param RefundDraft $draft
     */
    public function __construct(
        Context $context,
        RefundInput $input,
        RefundFacade $refunds,
        RefundNoticeText $notices,
        Presenter $presenter,
        LoggerInterface $logger,
        RefundForm $form,
        RefundDraft $draft
    ) {
        parent::__construct($context, $input, $refunds, $notices, $presenter, $logger);
        $this->form = $form;
        $this->draft = $draft;
    }

    /**
     * The posted form, whole
     *
     * @return array
     */
    protected function postedForm(): array
    {
        $request = $this->getRequest();
        $posted = $request instanceof HttpRequest ? $request->getPostValue() : null;

        return is_array($posted) ? $posted : [];
    }

    /**
     * The name of the user who asks, as the refund records it (LD-0092, LD-0103)
     *
     * A redirect with the reason where it cannot be recorded.
     *
     * @param mixed $orderId where to lead back to
     * @return string|Redirect
     */
    protected function creator(mixed $orderId): string|Redirect
    {
        try {
            return $this->input->creatorName($this->_auth->getUser()?->getUserName());
        } catch (RefundInputException $refusal) {
            $this->messageManager->addErrorMessage(
                $refusal->word() === RefundInputException::USER_NAME_UNSUPPORTED
                    ? __('Your user name has characters the refund record cannot hold. '
                        . 'A refund can be created under a user name without them.')
                    : __('A refund needs the name of the signed-in user.')
            );

            return $this->backToOrder($orderId);
        }
    }

    /**
     * The order, its payment record and the payment the page is about, from the local tables
     *
     * Read without asking a node (LD-0054); a redirect with the reason where there is none.
     *
     * @param mixed $orderId the order's entity id
     * @param mixed $source the payment's hash
     * @return array|Redirect `order`, `intent`, and `view`: what the page shows of them
     */
    protected function payment(mixed $orderId, mixed $source): array|Redirect
    {
        try {
            [$order, $intent] = $this->input->order($orderId);
        } catch (RefundInputException $refusal) {
            if ($refusal->word() === RefundInputException::ORDER_NOT_FOUND) {
                $this->messageManager->addErrorMessage(__('The order no longer exists.'));

                return $this->backToOrder(null);
            }
            $this->messageManager->addErrorMessage(__('Nothing can be paid back from this payment now.'));

            return $this->backToOrder($orderId);
        }

        try {
            $answer = $this->refunds->payments($intent);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the received payments of an order could not be read', [
                'order' => $orderId,
                'exception' => $error->getMessage(),
            ]);
            $this->messageManager->addErrorMessage(__('The received payments could not be loaded.'));

            return $this->backToOrder($orderId);
        }

        foreach ($answer['payments'] as $payment) {
            if ($payment['hash'] === $source && $payment['refunds'] !== null) {
                return ['order' => $order, 'intent' => $intent, 'view' => [
                    'orderId' => (string) (int) $order->getEntityId(),
                    'increment' => (string) $order->getIncrementId(),
                    'quoteCurrency' => (string) $answer['quoteCurrency'],
                    'payment' => $payment,
                ]];
            }
        }

        $this->messageManager->addErrorMessage(__('Nothing can be paid back from this payment now.'));

        return $this->backToOrder($orderId);
    }

    /**
     * The core's request from the form's typed values
     *
     * An address and its tags only where the customer named them, as typed.
     *
     * @param array $found payment()
     * @param string $creator
     * @param array $form RefundForm::read()
     * @return RefundRequest
     */
    protected function request(array $found, string $creator, array $form): RefundRequest
    {
        return $this->refunds->request(
            $found['order'],
            $found['intent'],
            $creator,
            ['sourceHash' => $found['view']['payment']['hash']] + $form['typed']
        );
    }

    /**
     * Back to the form of this order's payment
     *
     * @param array $view payment()['view']
     * @return Redirect
     */
    protected function toForm(array $view): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        return $redirect->setPath('ledgerdirect/refund/new', [
            'order_id' => $view['orderId'],
            'source' => $view['payment']['hash'],
        ]);
    }

    /**
     * The page, with what its block shows
     *
     * @param array $view payment()['view'] with `values`, `problems` and `preview`
     * @return Page
     */
    protected function page(array $view): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->getConfig()->getTitle()->prepend(__('Pay back a payment'));
        $block = $page->getLayout()->getBlock(self::BLOCK);
        if ($block instanceof AbstractBlock) {
            $block->setData('view', $view);
        }

        return $page;
    }
}
