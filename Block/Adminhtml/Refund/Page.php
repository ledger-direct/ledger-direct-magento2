<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Block\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * The pages "Pay back a payment": the form (refund/new) and the review (refund/preview)
 *
 * What they show comes from the controller as `view`: the order, the payment, the form's values,
 * the problems with the form and the core's preview.
 */
class Page extends Template
{
    /**
     * @var UrlInterface
     */
    private UrlInterface $backendUrl;

    /**
     * @var FormKey
     */
    private FormKey $formKey;

    /**
     * @var RefundNoticeText
     */
    private RefundNoticeText $notices;

    /**
     * @var Presenter
     */
    private Presenter $presenter;

    /**
     * @param Context $context
     * @param UrlInterface $backendUrl
     * @param FormKey $formKey
     * @param RefundNoticeText $notices
     * @param Presenter $presenter
     * @param array $data
     */
    public function __construct(
        Context $context,
        UrlInterface $backendUrl,
        FormKey $formKey,
        RefundNoticeText $notices,
        Presenter $presenter,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->backendUrl = $backendUrl;
        $this->formKey = $formKey;
        $this->notices = $notices;
        $this->presenter = $presenter;
    }

    /**
     * What the page shows
     *
     * @return array
     */
    public function view(): array
    {
        return (array) $this->getData('view');
    }

    /**
     * Where a form of the page posts to: preview, create, or new for the way back
     *
     * @param string $action
     * @return string
     */
    public function refundUrl(string $action): string
    {
        return $this->backendUrl->getUrl('ledgerdirect/refund/' . $action, []);
    }

    /**
     * The order's LedgerDirect tab
     *
     * @return string
     */
    public function orderUrl(): string
    {
        return $this->backendUrl->getUrl('sales/order/view', [
            'order_id' => $this->view()['orderId'],
            'active_tab' => ReceivedPayments::TAB,
        ]);
    }

    /**
     * The form key the page's forms send
     *
     * @return string
     */
    public function formKey(): string
    {
        return (string) $this->formKey->getFormKey();
    }

    /**
     * What the review carries on, to "Create" and back to the form: exactly the checked values
     *
     * @return array<string, string>
     */
    public function reviewed(): array
    {
        $view = $this->view();

        return ['order_id' => $view['orderId'], 'source' => $view['payment']['hash']] + $view['values'];
    }

    /**
     * A purpose as the tab names it
     *
     * @param string $purpose
     * @return string
     */
    public function purpose(string $purpose): string
    {
        return $this->presenter->purpose($purpose);
    }

    /**
     * A notice of the core as a sentence
     *
     * @param RefundNotice $notice
     * @return string
     */
    public function notice(RefundNotice $notice): string
    {
        return $this->notices->text($notice->code, $notice->context);
    }

    /**
     * What to do where the refund cannot go to the account the payment came from; null elsewhere
     *
     * @param RefundPreview $preview
     * @return string|null
     */
    public function wayOut(RefundPreview $preview): ?string
    {
        if ($preview->has(RefundNotice::SENDER_MAY_BE_SHARED) || $preview->has(RefundNotice::TAG_REQUIRED)) {
            return (string) __('Ask the customer for an address and a destination tag to pay back to.');
        }

        if ($preview->has(RefundNotice::CONFIRMATION_REQUIRED)) {
            return (string) __('No refund is created now: without that answer nothing can be paid back to the '
                . 'account the payment came from. Ask the customer for an address and a destination tag to pay '
                . 'back to.');
        }

        return null;
    }
}
