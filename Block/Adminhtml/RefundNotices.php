<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Block\Adminhtml;

use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;

/**
 * The refund notices at the top of every admin page (view/adminhtml/layout/default.xml); what
 * it shows, and to whom, is RefundNoticeBanner's
 */
class RefundNotices extends AbstractBlock
{
    /**
     * @var RefundNoticeBanner
     */
    private RefundNoticeBanner $banner;

    /**
     * @param Context $context
     * @param RefundNoticeBanner $banner
     * @param array $data
     */
    public function __construct(Context $context, RefundNoticeBanner $banner, array $data = [])
    {
        $this->banner = $banner;
        parent::__construct($context, $data);
    }

    /**
     * @inheritdoc
     */
    protected function _toHtml()
    {
        return $this->banner->html();
    }
}
