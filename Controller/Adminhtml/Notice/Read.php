<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Controller\Adminhtml\Notice;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Marks the refund notices of one kind read for the admin user who sends it: the ones the banner
 * showed them, by id per chain (RefundNoticeBanner's button)
 *
 * POST with the form key only; Magento refuses anything else before this runs. Read is per user:
 * nobody marks a notice read for anybody else (RefundNoticeStore). A user without the right for a
 * kind cannot mark its notices read, as they never saw them. The form is trusted no further: a
 * list that is not ids, or longer than the banner shows, is passed over, and of the ids only the
 * user's unread notices of that kind and chain are marked (RefundNoticeStore::markRead()).
 */
class Read extends Action implements HttpPostActionInterface
{
    /**
     * @var RefundNoticeStore
     */
    private RefundNoticeStore $notices;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param Context $context
     * @param RefundNoticeStore $notices
     * @param LoggerInterface $logger
     */
    public function __construct(Context $context, RefundNoticeStore $notices, LoggerInterface $logger)
    {
        parent::__construct($context);
        $this->notices = $notices;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $redirect->setRefererOrBaseUrl();

        $kind = $this->getRequest()->getParam('kind');
        $shown = $this->getRequest()->getParam('ids');
        $userId = (int) $this->_auth->getUser()?->getId();

        if (!is_string($kind) || !isset(RefundNoticeStore::RESOURCES[$kind]) || !is_array($shown) || $userId <= 0
            || !$this->_authorization->isAllowed(RefundNoticeStore::RESOURCES[$kind])
        ) {
            return $redirect;
        }

        try {
            foreach ([ChainCatalog::XRPL, ChainCatalog::XAHAU] as $chain) {
                $ids = $this->ids($shown[$chain] ?? null);
                if ($ids !== []) {
                    $this->notices->markRead($chain, $userId, $kind, $ids, time());
                }
            }
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: refund notices could not be marked read', [
                'kind' => $kind,
                'exception' => $error->getMessage(),
            ]);
            $this->messageManager->addErrorMessage(__('The notices could not be marked read.'));
        }

        return $redirect;
    }

    /**
     * The ids of one chain as the banner writes them ("17,15,12"), or none
     *
     * @param mixed $list
     * @return int[]
     */
    private function ids(mixed $list): array
    {
        if (!is_string($list) || preg_match('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9})*\z/', $list) !== 1) {
            return [];
        }
        $ids = array_map('intval', explode(',', $list));

        return count($ids) > RefundNoticeBanner::SHOWN ? [] : $ids;
    }

    /**
     * Either right will do here; execute() checks the one for the kind
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        foreach (RefundNoticeStore::RESOURCES as $resource) {
            if ($this->_authorization->isAllowed($resource)) {
                return true;
            }
        }

        return false;
    }
}
