<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Framework\Escaper;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tells the admin what about a refund should not go unseen, in three places: a notice that the
 * banner on every admin page shows to the users with the right for it, a comment in the order's
 * history, and the log
 *
 * - **A finding** (LD-0054): a transaction of the paying account that concerns a refund and did
 *   not execute it, or a payment of the customer on the order after its refund (LD-0096). The
 *   core hands a finding out once, in the look that returns it (LD-0098), so it is told here
 *   then or never. Shown to whoever may view orders.
 * - **A destination somebody entered** (LD-0050, LD-0092): the refund goes where a user of the
 *   shop said, not back to the account the payment came from. Shown to whoever may edit orders,
 *   with who it was, the order, the address and the tag.
 *
 * The texts are English and stored as written: one notice is shown to every user in whatever
 * language they work in. A login name and an order number are text, never markup: the order
 * history renders a comment as HTML with a few tags allowed, and a name such as `clerk<a` would
 * take the rest of the sentence with it, the destination included. So the comment is written as
 * HTML text, and the notice is escaped where it is shown.
 *
 * A notice must not be lost over a character the notice table refuses (RefundNoticeStore::add()):
 * a name may hold an emoji, which a connection with `SET NAMES utf8` cannot store. The text is
 * built once with anything that is not UTF-8 of the Basic Multilingual Plane replaced by U+FFFD,
 * and the notice and the comment carry that same text.
 *
 * Telling never fails what it tells about: the finding and the destination are on the refund
 * either way. A notice or a comment that cannot be written is logged.
 */
class RefundNotifier
{
    /**
     * @var RefundNoticeStore
     */
    private RefundNoticeStore $notices;

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var OrderStatusHistoryRepositoryInterface
     */
    private OrderStatusHistoryRepositoryInterface $historyRepository;

    /**
     * @var OrderStatusHistoryInterfaceFactory
     */
    private OrderStatusHistoryInterfaceFactory $historyFactory;

    /**
     * @var Escaper
     */
    private Escaper $escaper;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param RefundNoticeStore $notices
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderStatusHistoryRepositoryInterface $historyRepository
     * @param OrderStatusHistoryInterfaceFactory $historyFactory
     * @param Escaper $escaper
     * @param LoggerInterface $logger
     */
    public function __construct(
        RefundNoticeStore $notices,
        OrderRepositoryInterface $orderRepository,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        OrderStatusHistoryInterfaceFactory $historyFactory,
        Escaper $escaper,
        LoggerInterface $logger
    ) {
        $this->notices = $notices;
        $this->orderRepository = $orderRepository;
        $this->historyRepository = $historyRepository;
        $this->historyFactory = $historyFactory;
        $this->escaper = $escaper;
        $this->logger = $logger;
    }

    /**
     * A finding on a refund, as a look at the ledger returned it
     *
     * @param Refund $refund
     * @param RefundFinding $finding
     * @return void
     */
    public function finding(Refund $refund, RefundFinding $finding): void
    {
        $this->logger->warning('LedgerDirect: finding on a refund', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'network' => $refund->network,
            'order' => $refund->platformReference,
            'finding' => $finding->code,
            'hash' => $finding->hash,
            'result' => $finding->result,
        ]);

        $order = $this->order($refund);
        $number = $order === null ? null : (string) $order->getIncrementId();

        if ($finding->code === RefundFinding::PAYMENT_AFTER_REFUND) {
            // The customer's payment on the order, not a transaction of the paying account.
            $text = sprintf(
                'LedgerDirect: a payment arrived for %s after a refund of its money was created (%s, %s).'
                . ' Open the order to see what arrived.',
                $number === null ? 'an order' : 'order ' . $number,
                $finding->code,
                $finding->hash
            );
        } else {
            $text = sprintf(
                'LedgerDirect: a transaction of the paying account concerns a refund%s and did not execute it'
                . ' (%s, %s). Open the order to see what happened.',
                $number === null ? '' : ' of order ' . $number,
                $finding->code,
                $finding->hash
            );
        }

        $this->tell($refund, RefundNoticeStore::KIND_FINDING, $text, $order);
    }

    /**
     * A refund was created to a destination a user entered
     *
     * Nothing is told for one back to the sender, whose address is the ledger's.
     *
     * @param Refund $refund
     * @return void
     */
    public function destinationEntered(Refund $refund): void
    {
        if ($refund->destination->origin !== RefundDestination::ORIGIN_STATED) {
            return;
        }

        $this->logger->notice('LedgerDirect: refund created to an entered destination', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'network' => $refund->network,
            'order' => $refund->platformReference,
            'destination' => $refund->destination->account,
            'with_tag' => $refund->destination->tag !== null,
            'created_by' => $refund->createdBy,
        ]);

        $order = $this->order($refund);
        $text = sprintf(
            'LedgerDirect: %s created a refund%s to a destination entered by hand: %s, %s. It is not paid yet.',
            (string) $refund->createdBy,
            $order === null ? '' : ' of order ' . $order->getIncrementId(),
            $refund->destination->account,
            $refund->destination->tag === null
                ? 'without a destination tag'
                : 'destination tag ' . $refund->destination->tag
        );

        $this->tell($refund, RefundNoticeStore::KIND_DESTINATION, $text, $order);
    }

    /**
     * The notice, then the comment in the order's history; each on its own, neither ever throws
     *
     * @param Refund $refund
     * @param string $kind
     * @param string $text
     * @param OrderInterface|null $order
     * @return void
     */
    private function tell(Refund $refund, string $kind, string $text, ?OrderInterface $order): void
    {
        $text = $this->storable($text);

        try {
            $this->notices->add($refund, $kind, $text, time());
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: a notice about a refund could not be written', [
                'refund' => $refund->id,
                'kind' => $kind,
                'exception' => $error->getMessage(),
            ]);
        }

        if ($order === null) {
            return;
        }

        try {
            // Only the history row: saving the whole order would write back whatever it was loaded with.
            $comment = $this->historyFactory->create();
            $comment->setParentId((int) $order->getEntityId());
            $comment->setEntityName('order');
            $comment->setStatus((string) $order->getStatus());
            $comment->setComment((string) $this->escaper->escapeHtml($text));
            $comment->setIsCustomerNotified(0);
            $comment->setIsVisibleOnFront(0);
            $this->historyRepository->save($comment);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: a comment about a refund could not be written to its order', [
                'refund' => $refund->id,
                'order' => $refund->platformReference,
                'exception' => $error->getMessage(),
            ]);
        }
    }

    /**
     * The text with what the notice table refuses replaced by U+FFFD
     *
     * That is bytes that are not UTF-8, and characters outside the Basic Multilingual Plane.
     *
     * @param string $text
     * @return string
     */
    private function storable(string $text): string
    {
        $substitute = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            $text = mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($substitute);
        }

        return (string) preg_replace('/[^\x{0}-\x{FFFF}]/u', "\u{FFFD}", $text);
    }

    /**
     * The order the refund is filed under
     *
     * Null when it is gone or cannot be read; the notice is written without its number then.
     *
     * @param Refund $refund
     * @return OrderInterface|null
     */
    private function order(Refund $refund): ?OrderInterface
    {
        if (preg_match('/^[1-9]\d{0,9}\z/', $refund->platformReference) !== 1) {
            return null;
        }

        try {
            return $this->orderRepository->get((int) $refund->platformReference);
        } catch (Throwable $error) {
            $this->logger->warning('LedgerDirect: the order of a refund could not be read for its notice', [
                'refund' => $refund->id,
                'order' => $refund->platformReference,
                'exception' => $error->getMessage(),
            ]);

            return null;
        }
    }
}
