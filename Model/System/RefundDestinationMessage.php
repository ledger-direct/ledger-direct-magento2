<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model\System;

use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;

/**
 * Refunds created to a destination somebody entered: for whoever may edit orders, which is who
 * may enter one (LD-0050)
 */
class RefundDestinationMessage extends RefundNoticeMessage
{
    /**
     * @inheritdoc
     */
    public function getSeverity()
    {
        return self::SEVERITY_NOTICE;
    }

    /**
     * @inheritdoc
     */
    protected function kind(): string
    {
        return RefundNoticeStore::KIND_DESTINATION;
    }

    /**
     * @inheritdoc
     */
    protected function heading(int $count): string
    {
        return (string) ($count === 1
            ? __('A refund was created to a destination entered by hand:')
            : __('Refunds were created to destinations entered by hand:'));
    }
}
