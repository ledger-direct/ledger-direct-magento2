<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Whether a refund holds an order (LD-0095, LD-0096): the core's answer, asked of the refund
 * service of the intent's chain. A refund of the order's money under the order's entity id, on
 * the intent's network, open or executed, holds it; a cancelled one and returns hold nothing.
 * Never decided on the order's state in Magento.
 *
 * While a refund holds the order, no payment makes it paid by itself, the payment page asks for
 * nothing, and every status answered for it is `refund`.
 *
 * A class of its own, read-only: the payment page, the status endpoint and the payment block in
 * mails and PDFs ask it, and none of them needs what creates or books a refund.
 */
class RefundHold
{
    /**
     * @var RefundServices
     */
    private RefundServices $refundServices;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param RefundServices $refundServices
     * @param LoggerInterface $logger
     */
    public function __construct(RefundServices $refundServices, LoggerInterface $logger)
    {
        $this->refundServices = $refundServices;
        $this->logger = $logger;
    }

    /**
     * PaymentStatus::HOLD_OPEN, HOLD_EXECUTED, or null when no refund holds the order
     *
     * On a chain without refunds no table is asked.
     *
     * @param PaymentIntent $intent the order's payment record
     * @param int $orderId the order's entity id, what its refunds are filed under
     * @return string|null
     * @throws Throwable when the refund table cannot be read: what that means is the caller's
     */
    public function holdOn(PaymentIntent $intent, int $orderId): ?string
    {
        if ($orderId <= 0 || !in_array($intent->chain, $this->refundServices->chains(), true)) {
            return null;
        }

        return $this->refundServices->service($intent->chain)->holdOn($intent, (string) $orderId);
    }

    /**
     * The same for a status answer, a page or the payment block
     *
     * A refund table that cannot be read holds nothing there: the answer is that of an order
     * without a refund (LD-0095 OP3), and the error is logged. Only "paid" is kept back then,
     * where it would be set (OrderSettlementService).
     *
     * @param PaymentIntent $intent
     * @param int $orderId
     * @return string|null
     */
    public function shown(PaymentIntent $intent, int $orderId): ?string
    {
        try {
            return $this->holdOn($intent, $orderId);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refunds of an order could not be read, it is shown without them', [
                'order' => $orderId,
                'chain' => $intent->chain,
                'exception' => $error->getMessage(),
            ]);

            return null;
        }
    }
}
