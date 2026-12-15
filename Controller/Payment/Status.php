<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Payment;

use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Service\OrderAccess;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\OrderSettlementService;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Service\RefundHold;
use InvalidArgumentException;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The payment-status endpoint: "is this order paid?" while its customer watches the
 * payment page.
 *
 * The answer is the core's PaymentStatus payload (INVARIANTS.md, "Payment status") - the
 * same seven fields every LedgerDirect plugin returns - plus the one field only this
 * platform can build: `redirect`. It is present as soon as the order no longer waits for
 * its payment, whatever ended the wait: settled on the ledger, or canceled by the merchant
 * or by Magento's pending-payment cron, for which the contract has no state.
 *
 * While the order waits the ledger is synced (throttled per receiving account, see
 * SyncThrottle) and a hit settles the order right here - the customer need not come back
 * anywhere for the merchant to see "paid" or "payment incomplete".
 *
 * While a refund of the order's money holds the order, the answer is the core's status with the
 * hold passed in, `refund` (LD-0096), also for an order that no longer waits. An order that still
 * waits is synced all the same, so what arrives is stored, and the answer carries `redirect` to
 * the payment page, which then shows the notice and asks for nothing (LD-0095). A refund table
 * that cannot be read holds nothing for this answer: it is that of an order without a refund.
 *
 * A frontend controller rather than a webapi.xml route on purpose: the REST layer wraps
 * the answer in its own envelope and knows only ACL resources or `anonymous`, which is
 * exactly the hole this replaces. Guarded by the order's key or the session it belongs to,
 * see OrderAccess; 403 for anything else, without telling whether the order exists.
 */
class Status implements HttpGetActionInterface
{
    /**
     * @var RequestInterface
     */
    private RequestInterface $request;

    /**
     * @var JsonFactory
     */
    private JsonFactory $jsonFactory;

    /**
     * @var OrderAccess
     */
    private OrderAccess $orderAccess;

    /**
     * @var OrderPaymentService
     */
    private OrderPaymentService $orderPaymentService;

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
     * @var RefundHold
     */
    private RefundHold $refundHold;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param OrderAccess $orderAccess
     * @param OrderPaymentService $orderPaymentService
     * @param OrderSettlementService $settlementService
     * @param SettlementPolicy $settlementPolicy
     * @param PaymentRedirect $paymentRedirect
     * @param LoggerInterface $logger
     * @param RefundHold $refundHold
     */
    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        OrderAccess $orderAccess,
        OrderPaymentService $orderPaymentService,
        OrderSettlementService $settlementService,
        SettlementPolicy $settlementPolicy,
        PaymentRedirect $paymentRedirect,
        LoggerInterface $logger,
        RefundHold $refundHold
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->orderAccess = $orderAccess;
        $this->orderPaymentService = $orderPaymentService;
        $this->settlementService = $settlementService;
        $this->settlementPolicy = $settlementPolicy;
        $this->paymentRedirect = $paymentRedirect;
        $this->logger = $logger;
        $this->refundHold = $refundHold;
    }

    /**
     * Answer the contract payload for the order in the request
     *
     * @return Json
     */
    public function execute(): Json
    {
        $order = $this->orderAccess->authorisedOrder($this->request);

        if ($order === null) {
            return $this->respond(403, ['error' => 'forbidden']);
        }

        try {
            $intent = $this->orderPaymentService->readPaymentIntent($order);
        } catch (InvalidArgumentException $exception) {
            $this->logger->error('LedgerDirect: status asked for an order with an unreadable payment record', [
                'order' => $order->getIncrementId(),
                'exception' => $exception->getMessage(),
            ]);

            return $this->respond(500, ['error' => 'payment_intent_unreadable']);
        }

        if ($intent === null) {
            // The page renders no poll URL for such an order; this only answers a hand-made request.
            return $this->respond(404, ['error' => 'no_payment_intent']);
        }

        if ($this->orderPaymentService->isAwaitingPayment($order)) {
            $intent = $this->syncAndSettle($order) ?? $intent;
        }

        $orderId = (int) $order->getEntityId();
        $hold = $this->refundHold->shown($intent, $orderId);
        $payload = PaymentStatus::fromIntent($intent, $this->settlementPolicy, null, $hold)->toArray();

        // Read fresh, not from the object above: a settlement in this very request leaves it stale.
        // A settled payment always moves the page on: its poll ends here, also while another run
        // is still booking the order or a failed booking waits for the cron.
        if ($payload['state'] === PaymentStatus::SETTLED
            || !$this->orderPaymentService->isAwaitingPaymentById($orderId)
        ) {
            $payload['redirect'] = $this->paymentRedirect->target($order);
        } elseif ($hold !== null) {
            $payload['redirect'] = $this->paymentRedirect->paymentPage($order);
        }

        return $this->respond(200, $payload);
    }

    /**
     * Sync the ledger for the order and settle it on a hit
     *
     * A failure here is logged and the poll still answers from the stored intent: the next
     * poll, or the cron, tries again.
     *
     * @param OrderInterface $order
     * @return \Hardcastle\LedgerDirect\Core\Payment\PaymentIntent|null the fulfilled intent, if any
     */
    private function syncAndSettle(OrderInterface $order): ?\Hardcastle\LedgerDirect\Core\Payment\PaymentIntent
    {
        try {
            $fulfilledIntent = $this->orderPaymentService->syncOrderTransaction($order, true);

            if ($fulfilledIntent !== null) {
                $this->settlementService->settle($order, $fulfilledIntent);
            }

            return $fulfilledIntent;
        } catch (Throwable $exception) {
            $this->logger->error('LedgerDirect: status check could not sync or settle the order', [
                'order' => $order->getIncrementId(),
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * A JSON answer that no cache may hold on to
     *
     * @param int $httpStatus
     * @param array $payload
     * @return Json
     */
    private function respond(int $httpStatus, array $payload): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHttpResponseCode($httpStatus);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setData($payload);

        return $result;
    }
}
