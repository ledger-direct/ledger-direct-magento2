<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model\System;

use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;

/**
 * Findings on refunds, a payment after a refund among them: for whoever may view orders
 */
class RefundFindingMessage extends RefundNoticeMessage
{
    /**
     * @inheritdoc
     */
    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    /**
     * @inheritdoc
     */
    protected function kind(): string
    {
        return RefundNoticeStore::KIND_FINDING;
    }

    /**
     * @inheritdoc
     */
    protected function heading(int $count): string
    {
        return (string) ($count === 1
            ? __('LedgerDirect has a finding on a refund that you have not marked read:')
            : __('LedgerDirect has findings on refunds that you have not marked read:'));
    }
}
