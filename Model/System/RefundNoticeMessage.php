<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model\System;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The refund notices of one kind as one of Magento's system messages, for the admin user who is
 * looking: shown only with the right for that kind (RefundNoticeStore::RESOURCES) and only while
 * the user has notices of it they have not marked read
 *
 * Magento keeps one message per class, so the notices of a kind are one message: how many there
 * are, the newest few as written, and a button that marks them read for this user. Its identity
 * changes with the notices it shows, so a new notice comes up as a new message.
 *
 * The text is HTML. The notification area puts it into the page as it is, and the other places
 * escape it without encoding an entity twice, so every stored text is escaped here, once.
 *
 * Magento asks a message on every admin page. Nothing here throws: a table that cannot be read
 * (before setup:upgrade, say) shows no message and is logged once per request.
 */
abstract class RefundNoticeMessage implements MessageInterface
{
    /**
     * Notices written out in the message; the rest are counted
     */
    private const SHOWN = 5;

    /**
     * @var RefundNoticeStore
     */
    private RefundNoticeStore $notices;

    /**
     * @var AuthorizationInterface
     */
    private AuthorizationInterface $authorization;

    /**
     * @var UserContextInterface
     */
    private UserContextInterface $userContext;

    /**
     * @var UrlInterface
     */
    private UrlInterface $url;

    /**
     * @var FormKey
     */
    private FormKey $formKey;

    /**
     * @var Escaper
     */
    private Escaper $escaper;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var array<string, array<int, array{id: int, kind: string, text: string, created_at: int}>>|null
     */
    private ?array $unread = null;

    /**
     * @param RefundNoticeStore $notices
     * @param AuthorizationInterface $authorization
     * @param UserContextInterface $userContext
     * @param UrlInterface $url
     * @param FormKey $formKey
     * @param Escaper $escaper
     * @param LoggerInterface $logger
     */
    public function __construct(
        RefundNoticeStore $notices,
        AuthorizationInterface $authorization,
        UserContextInterface $userContext,
        UrlInterface $url,
        FormKey $formKey,
        Escaper $escaper,
        LoggerInterface $logger
    ) {
        $this->notices = $notices;
        $this->authorization = $authorization;
        $this->userContext = $userContext;
        $this->url = $url;
        $this->formKey = $formKey;
        $this->escaper = $escaper;
        $this->logger = $logger;
    }

    /**
     * The kind of notice this message shows, RefundNoticeStore::KIND_*
     *
     * @return string
     */
    abstract protected function kind(): string;

    /**
     * The first line, for this many notices, in the user's language (the notices are English)
     *
     * @param int $count
     * @return string plain text
     */
    abstract protected function heading(int $count): string;

    /**
     * @inheritdoc
     */
    public function getIdentity()
    {
        $ids = [];
        foreach ($this->unread() as $chain => $notices) {
            $ids[] = $chain . ':' . implode(',', array_column($notices, 'id'));
        }

        // md5() names the set of notices; it protects nothing.
        // phpcs:ignore Magento2.Security.InsecureFunction
        return 'ledger_direct_refund_' . $this->kind() . '_' . md5(implode('|', $ids));
    }

    /**
     * @inheritdoc
     */
    public function isDisplayed()
    {
        return $this->count() > 0;
    }

    /**
     * @inheritdoc
     */
    public function getText()
    {
        $all = array_merge(...array_values($this->unread()));
        // Newest first across both chains.
        usort($all, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        $count = $this->count();

        $lines = [$this->escape($this->heading($count))];
        foreach (array_slice($all, 0, self::SHOWN) as $notice) {
            $lines[] = $this->escape($notice['text']);
        }
        if ($count > self::SHOWN) {
            // Each chain reads at most MAX_UNREAD; past that the count is a floor.
            $capped = max(array_map('count', $this->unread())) >= RefundNoticeStore::MAX_UNREAD;
            $lines[] = $this->escape((string) ($capped
                ? __('And many more.')
                : __('And %1 more.', $count - self::SHOWN)));
        }

        return implode('<br>', $lines) . $this->markReadForm();
    }

    /**
     * A button that marks what the message shows read for this user
     *
     * Up to the newest notice of each chain: one that arrives later stays unread.
     *
     * @return string HTML
     */
    private function markReadForm(): string
    {
        $fields = [
            'form_key' => $this->formKey->getFormKey(),
            'kind' => $this->kind(),
        ];
        foreach ($this->unread() as $chain => $notices) {
            if ($notices !== []) {
                $fields['through[' . $chain . ']'] = (string) $notices[0]['id'];
            }
        }

        $html = '<form method="post" action="'
            . $this->escaper->escapeUrl($this->url->getUrl('ledgerdirect/notice/read')) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . $this->escaper->escapeHtmlAttr($name)
                . '" value="' . $this->escaper->escapeHtmlAttr($value) . '">';
        }

        return $html . '<button type="submit" class="action-secondary">'
            . $this->escaper->escapeHtml(__('Mark as read')) . '</button></form>';
    }

    /**
     * Plain text as HTML
     *
     * @param string $text
     * @return string
     */
    private function escape(string $text): string
    {
        return (string) $this->escaper->escapeHtml($text);
    }

    /**
     * How many unread notices of this kind the user has, both chains
     *
     * @return int
     */
    private function count(): int
    {
        return array_sum(array_map('count', $this->unread()));
    }

    /**
     * The user's unread notices of this kind, by chain, read once per request
     *
     * None without the right for the kind, without a user, or when the tables cannot be read.
     *
     * @return array<string, array<int, array{id: int, kind: string, text: string, created_at: int}>>
     */
    private function unread(): array
    {
        if ($this->unread !== null) {
            return $this->unread;
        }

        $this->unread = [];
        $userId = $this->userContext->getUserType() === UserContextInterface::USER_TYPE_ADMIN
            ? (int) $this->userContext->getUserId()
            : 0;
        if ($userId <= 0 || !$this->authorization->isAllowed(RefundNoticeStore::RESOURCES[$this->kind()])) {
            return $this->unread;
        }

        try {
            foreach ([ChainCatalog::XRPL, ChainCatalog::XAHAU] as $chain) {
                $this->unread[$chain] = $this->notices->unread($chain, $userId, [$this->kind()]);
            }
        } catch (Throwable $error) {
            $this->unread = [];
            $this->logger->error('LedgerDirect: the refund notices could not be read', [
                'kind' => $this->kind(),
                'exception' => $error->getMessage(),
            ]);
        }

        return $this->unread;
    }
}
