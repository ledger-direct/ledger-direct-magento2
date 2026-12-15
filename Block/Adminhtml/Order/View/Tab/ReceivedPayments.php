<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab;

use Hardcastle\LedgerDirect\Model\PaymentMethods;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\Block\Widget\Tab\TabInterface;
use Magento\Backend\Block\Widget\Tabs;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The tab "LedgerDirect" in the admin's order view (view/adminhtml/layout/sales_order_view.xml):
 * the payments the order received, each with its refunds
 *
 * Shown for an order paid with one of the module's methods to users who may view orders, whatever
 * the order's state: a cancelled or closed order can have received money too.
 *
 * Opening the order asks no node (LD-0054): the tab reads the local tables alone
 * (RefundFacade::payments()). The ledger is read when somebody asks, with "Refresh"
 * (Controller\Adminhtml\Payments\Refresh). Nothing here throws into the order view: a record or
 * a table that cannot be read is named in the tab and logged.
 */
class ReceivedPayments extends Template implements TabInterface
{
    /**
     * The tab's name in the layout, which also opens it (`active_tab`)
     */
    public const TAB = 'ledger_direct_payments';

    /**
     * Who sees the tab, and who may refresh it: whoever may view orders
     */
    public const RESOURCE = 'Magento_Sales::actions_view';

    /**
     * Who may withdraw a refund and name the transaction that paid it: whoever may edit orders
     */
    public const EDIT_RESOURCE = 'Magento_Sales::actions_edit';

    /**
     * @var string
     */
    protected $_template = 'Hardcastle_LedgerDirect::order/view/tab/received-payments.phtml';

    /**
     * @var AuthorizationInterface
     */
    private AuthorizationInterface $authorization;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPayments;

    /**
     * @var PaymentMethods
     */
    private PaymentMethods $paymentMethods;

    /**
     * @var RefundFacade
     */
    private RefundFacade $refunds;

    /**
     * @var Presenter
     */
    private Presenter $presenter;

    /**
     * @var UrlInterface
     */
    private UrlInterface $backendUrl;

    /**
     * @var FormKey
     */
    private FormKey $formKey;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var OrderInterface|null
     */
    private ?OrderInterface $order = null;

    /**
     * @var bool
     */
    private bool $orderRead = false;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $view = null;

    /**
     * @param Context $context
     * @param AuthorizationInterface $authorization
     * @param OrderPaymentService $orderPayments
     * @param PaymentMethods $paymentMethods
     * @param RefundFacade $refunds
     * @param Presenter $presenter
     * @param UrlInterface $backendUrl
     * @param FormKey $formKey
     * @param LoggerInterface $logger
     * @param array $data
     */
    public function __construct(
        Context $context,
        AuthorizationInterface $authorization,
        OrderPaymentService $orderPayments,
        PaymentMethods $paymentMethods,
        RefundFacade $refunds,
        Presenter $presenter,
        UrlInterface $backendUrl,
        FormKey $formKey,
        LoggerInterface $logger,
        array $data = []
    ) {
        $this->authorization = $authorization;
        $this->orderPayments = $orderPayments;
        $this->paymentMethods = $paymentMethods;
        $this->refunds = $refunds;
        $this->presenter = $presenter;
        $this->backendUrl = $backendUrl;
        $this->formKey = $formKey;
        $this->logger = $logger;
        parent::__construct($context, $data);
    }

    /**
     * @inheritdoc
     */
    public function getTabLabel()
    {
        return __('LedgerDirect');
    }

    /**
     * @inheritdoc
     */
    public function getTabTitle()
    {
        return __('Received payments and refunds');
    }

    /**
     * Only for an order paid with one of the module's methods, and only for users who may view orders
     *
     * @return bool
     */
    public function canShowTab()
    {
        $order = $this->order();
        $method = $order === null ? null : $order->getPayment()?->getMethod();

        return is_string($method) && in_array($method, $this->paymentMethods->codes(), true)
            && $this->authorization->isAllowed(self::RESOURCE);
    }

    /**
     * @inheritdoc
     */
    public function isHidden()
    {
        return false;
    }

    /**
     * What the template renders
     *
     * `problem` names what could not be read, null when nothing; the rest is the presenter's.
     *
     * @return array
     */
    public function view(): array
    {
        if ($this->view === null) {
            $this->view = $this->read();
        }

        return $this->view;
    }

    /**
     * Where "Refresh" posts to
     *
     * @return string
     */
    public function refreshUrl(): string
    {
        return $this->backendUrl->getUrl('ledgerdirect/payments/refresh', [
            'order_id' => (int) $this->order()?->getEntityId(),
        ]);
    }

    /**
     * Whether the user may edit orders: withdraw a refund, name the transaction that paid it
     *
     * @return bool
     */
    public function canEdit(): bool
    {
        return $this->authorization->isAllowed(self::EDIT_RESOURCE);
    }

    /**
     * Where a refund tile's form posts to: look, cancel or attach
     *
     * @param string $action
     * @return string
     */
    public function refundUrl(string $action): string
    {
        return $this->backendUrl->getUrl('ledgerdirect/refund/' . $action, []);
    }

    /**
     * Where a payment's "Refund" leads: the page "Pay back a payment"
     *
     * @param string $hash the payment's
     * @return string
     */
    public function newRefundUrl(string $hash): string
    {
        return $this->backendUrl->getUrl('ledgerdirect/refund/new', [
            'order_id' => (int) $this->order()?->getEntityId(),
            'source' => $hash,
        ]);
    }

    /**
     * The form key "Refresh" sends
     *
     * @return string
     */
    public function formKey(): string
    {
        return (string) $this->formKey->getFormKey();
    }

    /**
     * What the tab's script needs to open this tab when the request asks for it (`active_tab`, as
     * "Refresh" does); null on every other request
     *
     * Magento's tabs widget looks the tab up by the id that its link shares with the link's list
     * item, finds the item and opens the first tab; the script opens this one through the widget.
     *
     * @return array{tabs: string, link: string}|null the ids of the tabs widget and of this tab's link
     */
    public function activation(): ?array
    {
        if ($this->getRequest()->getParam('active_tab') !== self::TAB) {
            return null;
        }

        try {
            $tabs = $this->getParentBlock();
        } catch (LocalizedException $error) {
            return null;
        }

        return $tabs instanceof Tabs
            ? ['tabs' => (string) $tabs->getId(), 'link' => (string) $tabs->getTabId($this)]
            : null;
    }

    /**
     * The order the page shows, from the request, as Magento's order view loaded it
     *
     * @return OrderInterface|null
     */
    private function order(): ?OrderInterface
    {
        if (!$this->orderRead) {
            $this->orderRead = true;
            $id = $this->getRequest()->getParam('order_id');
            if (is_string($id) && preg_match('/^[1-9]\d{0,9}\z/', $id) === 1) {
                try {
                    $this->order = $this->orderPayments->getOrderById((int) $id);
                } catch (Throwable $error) {
                    $this->order = null;
                }
            }
        }

        return $this->order;
    }

    /**
     * The received payments from the local tables, never from the ledger
     *
     * @return array<string, mixed>
     */
    private function read(): array
    {
        $order = $this->order();
        if ($order === null) {
            return ['problem' => 'unavailable'];
        }

        try {
            $intent = $this->orderPayments->readPaymentIntent($order);
        } catch (Throwable $error) {
            $this->logger->warning('LedgerDirect: the payment record of an order could not be read', [
                'order' => $order->getEntityId(),
                'exception' => $error->getMessage(),
            ]);

            return ['problem' => 'unreadable_record'];
        }

        if ($intent === null) {
            return ['problem' => 'no_record'];
        }

        if (!$this->refunds->hasRefunds($intent->chain)) {
            return ['problem' => 'no_refunds', 'chain' => $intent->chain];
        }

        try {
            return ['problem' => null] + $this->presenter->present($this->refunds->payments($intent));
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the received payments of an order could not be read', [
                'order' => $order->getEntityId(),
                'exception' => $error->getMessage(),
            ]);

            return ['problem' => 'unavailable'];
        }
    }
}
