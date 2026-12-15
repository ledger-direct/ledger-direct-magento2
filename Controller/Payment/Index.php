<?php declare(strict_types=1);
/**
 * Copyright (c) Alexander Busse | Hardcastle Technologies.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Hardcastle\LedgerDirect\Controller\Payment;

use Hardcastle\LedgerDirect\Api\XrpPaymentServiceInterface;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Price\PriceUnavailableException;
use Hardcastle\LedgerDirect\Service\OrderAccess;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\OrderSettlementService;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Service\RefundHold;
use InvalidArgumentException;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * The payment page: amount, receiving account and destination tag, in one of the five
 * states of the payment-status contract.
 *
 * No login required: the order's key (or the session the order belongs to) authorises the
 * request, see OrderAccess. A guest who has just placed the order arrives with the entity
 * id only and is sent once more to this page with the key, so the address bar carries the
 * URL that still works in an hour, in another browser.
 *
 * An order that has no quote yet is quoted here. Without a price - the oracles down or
 * disagreeing - the page says so and offers to try again; nothing is stored and no stale
 * rate stands in.
 *
 * While a refund of the order's money holds an order that still waits, the page is a notice that
 * the money is being refunded or was refunded: no amount, no account, no QR code, no poll and no
 * quote (LD-0095). It carries `data-ld-refund-notice` and not `data-ld-page`, so the page script
 * does not start. The ledger is synced before, as for every view, so what arrives is stored.
 */
class Index implements HttpGetActionInterface
{
    /**
     * @var Session
     */
    private Session $customerSession;

    /**
     * @var RequestInterface
     */
    private RequestInterface $request;

    /**
     * @var PageFactory
     */
    private PageFactory $pageFactory;

    /**
     * @var RedirectFactory
     */
    private RedirectFactory $redirectFactory;

    /**
     * @var UrlInterface
     */
    private UrlInterface $urlBuilder;

    /**
     * @var FormKey
     */
    private FormKey $formKey;

    /**
     * @var OrderAccess
     */
    private OrderAccess $orderAccess;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPaymentService;

    /**
     * @var XrpPaymentServiceInterface
     */
    private XrpPaymentServiceInterface $xrpPaymentService;

    /**
     * @var OrderSettlementService
     */
    private OrderSettlementService $settlementService;

    /**
     * @var SettlementPolicy
     */
    private SettlementPolicy $settlementPolicy;

    /**
     * @var PaymentRedirect
     */
    private PaymentRedirect $paymentRedirect;

    /**
     * @var ManagerInterface
     */
    private ManagerInterface $messageManager;

    /**
     * @var RefundHold
     */
    private RefundHold $refundHold;

    /**
     * @param Session $customerSession
     * @param RequestInterface $request
     * @param PageFactory $pageFactory
     * @param RedirectFactory $redirectFactory
     * @param UrlInterface $urlBuilder
     * @param FormKey $formKey
     * @param OrderAccess $orderAccess
     * @param OrderPaymentService $orderPaymentService
     * @param XrpPaymentServiceInterface $xrpPaymentService
     * @param OrderSettlementService $settlementService
     * @param SettlementPolicy $settlementPolicy
     * @param PaymentRedirect $paymentRedirect
     * @param ManagerInterface $messageManager
     * @param RefundHold $refundHold
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        Session $customerSession,
        RequestInterface $request,
        PageFactory $pageFactory,
        RedirectFactory $redirectFactory,
        UrlInterface $urlBuilder,
        FormKey $formKey,
        OrderAccess $orderAccess,
        OrderPaymentService $orderPaymentService,
        XrpPaymentServiceInterface $xrpPaymentService,
        OrderSettlementService $settlementService,
        SettlementPolicy $settlementPolicy,
        PaymentRedirect $paymentRedirect,
        ManagerInterface $messageManager,
        RefundHold $refundHold
    ) {
        $this->customerSession = $customerSession;
        $this->request = $request;
        $this->pageFactory = $pageFactory;
        $this->redirectFactory = $redirectFactory;
        $this->urlBuilder = $urlBuilder;
        $this->formKey = $formKey;
        $this->orderAccess = $orderAccess;
        $this->orderPaymentService = $orderPaymentService;
        $this->xrpPaymentService = $xrpPaymentService;
        $this->settlementService = $settlementService;
        $this->settlementPolicy = $settlementPolicy;
        $this->paymentRedirect = $paymentRedirect;
        $this->messageManager = $messageManager;
        $this->refundHold = $refundHold;
    }

    /**
     * Sync the order's XRPL payment and render the payment page, or send the customer on once it no longer waits
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $order = $this->orderAccess->authorisedOrder($this->request);

        if ($order === null) {
            // Same answer for "no such order" and "not yours": neither is told apart.
            return $this->redirectFactory->create()->setPath(
                $this->customerSession->isLoggedIn() ? 'sales/order/history' : 'sales/guest/form'
            );
        }

        $orderId = (int) $order->getEntityId();
        $key = $this->orderAccess->keyOf($order);

        if (!$this->orderAccess->hasValidKey($this->request, $order)) {
            return $this->redirectFactory->create()->setPath('ledger-direct/payment/index', [
                OrderAccess::ORDER_ID_PARAMETER => $orderId,
                OrderAccess::KEY_PARAMETER => $key,
            ]);
        }

        /*
         * Synced on render so the first page after the checkout shows the current state;
         * throttled so a reload costs no node request. A hit settles the order right here,
         * as the status endpoint does. Something arriving on the tag is not the same as the
         * order being paid: a short payment, or one in the wrong asset, keeps the customer
         * here and the page tells them what is missing. Only an order that no longer waits -
         * settled, or closed by the merchant - leaves the page.
         */
        if ($this->orderPaymentService->isAwaitingPayment($order)) {
            $fulfilledIntent = $this->orderPaymentService->syncOrderTransaction($order, true);

            if ($fulfilledIntent !== null) {
                $this->settlementService->settle($order, $fulfilledIntent);
            }
        }

        if (!$this->orderPaymentService->isAwaitingPaymentById($orderId)) {
            return $this->redirectFactory->create()->setUrl($this->paymentRedirect->target($order));
        }

        $hold = $this->holdOf($order, $orderId);

        if ($hold !== null) {
            return $this->refundNoticePage($order, $hold);
        }

        $pageUrl = $this->urlBuilder->getUrl('ledger-direct/payment/index', [
            OrderAccess::ORDER_ID_PARAMETER => $orderId,
            OrderAccess::KEY_PARAMETER => $key,
        ]);

        try {
            $paymentInfo = $this->xrpPaymentService->getPaymentDetails($order);
        } catch (PriceUnavailableException $exception) {
            return $this->priceUnavailablePage($order, $pageUrl);
        }

        $intent = $this->orderPaymentService->readPaymentIntent($order);
        $status = PaymentStatus::fromIntent($intent, $this->settlementPolicy);

        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('LedgerDirect.paymentPage.pageTitle'));
        $block = $page->getLayout()->getBlock('ledger-direct.payment.index');
        $block->setData('payment_info', $paymentInfo);
        $block->setData('payment_intent', $intent);
        $block->setData('payment_status', $status);
        $block->setData('has_expiry', $intent->expiry !== null);
        $block->setData('access_key', $key);
        $block->setData('form_key', $this->formKey->getFormKey());
        $block->setData('poll_url', $this->urlBuilder->getUrl('ledger-direct/payment/status', [
            OrderAccess::ORDER_ID_PARAMETER => $orderId,
            OrderAccess::KEY_PARAMETER => $key,
        ]));
        // The page's own URL with the key: the check form posts nothing, it reloads - a render is a sync.
        $block->setData('page_url', $pageUrl);
        $block->setData('refresh_url', $this->urlBuilder->getUrl('ledger-direct/payment/refresh'));
        // A refresh that found no price comes back here once to say so; the expired quote stays.
        $block->setData('requote_failed', $this->messageManager->getMessages(
            true,
            Refresh::PRICE_UNAVAILABLE_GROUP
        )->getCount() > 0);
        // Where the success view sends the customer, the same target the status endpoint's redirect names.
        $block->setData('redirect_url', $this->paymentRedirect->target($order));

        return $page;
    }

    /**
     * The hold on the order, from its stored payment record; none without a readable one
     *
     * @param OrderInterface $order
     * @param int $orderId
     * @return string|null
     */
    private function holdOf(OrderInterface $order, int $orderId): ?string
    {
        try {
            $intent = $this->orderPaymentService->readPaymentIntent($order);
        } catch (InvalidArgumentException $exception) {
            return null;
        }

        return $intent === null ? null : $this->refundHold->shown($intent, $orderId);
    }

    /**
     * The notice in place of the payment page: nothing to pay with, only where the order is
     *
     * @param OrderInterface $order
     * @param string $hold PaymentStatus::HOLD_OPEN or HOLD_EXECUTED
     * @return Page
     */
    private function refundNoticePage(OrderInterface $order, string $hold): Page
    {
        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('LedgerDirect.paymentPage.refundNoticeTitle'));
        $block = $page->getLayout()->getBlock('ledger-direct.payment.index');
        $block->setTemplate('Hardcastle_LedgerDirect::payment/refund-notice.phtml');
        $block->setData('order_number', (string) $order->getIncrementId());
        $block->setData('refund_hold', $hold);
        $block->setData('order_url', $this->paymentRedirect->target($order));

        return $page;
    }

    /**
     * The page for an order that could not be quoted: no amount, no account, only "try again"
     *
     * The retry is a reload of the payment page, which quotes again.
     *
     * @param OrderInterface $order
     * @param string $pageUrl
     * @return Page
     */
    private function priceUnavailablePage(OrderInterface $order, string $pageUrl): Page
    {
        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('LedgerDirect.paymentPage.pageTitle'));
        $block = $page->getLayout()->getBlock('ledger-direct.payment.index');
        $block->setTemplate('Hardcastle_LedgerDirect::payment/price-unavailable.phtml');
        $block->setData('order_number', (string) $order->getIncrementId());
        $block->setData('page_url', $pageUrl);

        return $page;
    }
}
