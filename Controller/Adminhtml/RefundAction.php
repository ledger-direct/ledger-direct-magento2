<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the admin's refund actions share (Controller\Adminhtml\Refund\*): the input rules of
 * RefundInput, the way back to the order's LedgerDirect tab, and the core's notices as messages
 *
 * Creating, withdrawing and naming the paying transaction need the right to edit orders; reading a
 * refund needs the right to view them (LD-0050, LD-0092). No permission of its own.
 */
abstract class RefundAction extends Action
{
    /**
     * Whoever may edit orders
     */
    public const ADMIN_RESOURCE = 'Magento_Sales::actions_edit';

    /**
     * @var RefundInput
     */
    protected RefundInput $input;

    /**
     * @var RefundFacade
     */
    protected RefundFacade $refunds;

    /**
     * @var RefundNoticeText
     */
    protected RefundNoticeText $notices;

    /**
     * @var Presenter
     */
    protected Presenter $presenter;

    /**
     * @var LoggerInterface
     */
    protected LoggerInterface $logger;

    /**
     * @param Context $context
     * @param RefundInput $input
     * @param RefundFacade $refunds
     * @param RefundNoticeText $notices
     * @param Presenter $presenter
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        RefundInput $input,
        RefundFacade $refunds,
        RefundNoticeText $notices,
        Presenter $presenter,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->input = $input;
        $this->refunds = $refunds;
        $this->notices = $notices;
        $this->presenter = $presenter;
        $this->logger = $logger;
    }

    /**
     * A field of the posted form, as it was posted: text, a list, or null
     *
     * @param string $field
     * @return mixed
     */
    protected function posted(string $field): mixed
    {
        $request = $this->getRequest();

        return $request instanceof HttpRequest ? $request->getPostValue($field) : null;
    }

    /**
     * The refund a tile's form names in `refund_id`; null, and said, when there is none
     *
     * @return Refund|null
     */
    protected function postedRefund(): ?Refund
    {
        try {
            return $this->input->refund($this->posted('refund_id'));
        } catch (RefundInputException $refusal) {
            $this->messageManager->addErrorMessage(__('The refund no longer exists.'));

            return null;
        }
    }

    /**
     * Back to the LedgerDirect tab of the order; to the order grid without one
     *
     * @param string|null $orderId the order's entity id, as a refund is filed under it
     * @return Redirect
     */
    protected function backToOrder(?string $orderId): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        try {
            $orderId = $this->input->orderId($orderId, 'order_id');
        } catch (RefundInputException $refusal) {
            return $redirect->setPath('sales/order/');
        }

        return $redirect->setPath('sales/order/view', [
            'order_id' => (int) $orderId,
            'active_tab' => ReceivedPayments::TAB,
        ]);
    }

    /**
     * The core's reasons for a refusal, each as an error
     *
     * @param RefundRefusedException $refused
     * @return void
     */
    protected function tellRefusal(RefundRefusedException $refused): void
    {
        foreach ($refused->notices as $notice) {
            $this->messageManager->addErrorMessage($this->notices->text($notice->code, $notice->context));
        }
    }

    /**
     * Logs what failed with a refund
     *
     * @param string $what
     * @param Refund $refund
     * @param Throwable $error
     * @return void
     */
    protected function logFailure(string $what, Refund $refund, Throwable $error): void
    {
        $this->logger->error('LedgerDirect: ' . $what, [
            'refund' => $refund->id,
            'order' => $refund->platformReference,
            'exception' => $error->getMessage(),
        ]);
    }
}
