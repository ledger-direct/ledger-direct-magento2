<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model\Notice;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The refund notices the admin user who is looking has not marked read, as a banner at the top of
 * every admin page (Block\Adminhtml\RefundNotices)
 *
 * One box per kind, each only with the right for that kind (RefundNoticeStore::RESOURCES): how
 * many there are, the newest few as written, and a button that marks those few read for this user.
 * A user who has the right for no kind costs no query; one who has it costs one per kind.
 *
 * The module renders this itself rather than as one of Magento's system messages: those show
 * only to roles that may see the notifications list, and an entered destination has to reach
 * whoever may edit orders.
 *
 * Nothing here throws: a table that cannot be read (before setup:upgrade, say) shows nothing
 * and is logged.
 */
class RefundNoticeBanner
{
    /**
     * Notices written out per kind, and marked read by its button; the rest are counted
     */
    public const SHOWN = 5;

    /**
     * The kinds in the order shown, with the look of their box
     */
    private const KINDS = [
        RefundNoticeStore::KIND_FINDING => 'message-warning',
        RefundNoticeStore::KIND_DESTINATION => 'message-notice',
    ];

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
     * The banner for the admin user who is looking
     *
     * Empty without an admin user, without a right for a kind, or without an unread notice.
     *
     * @return string HTML
     */
    public function html(): string
    {
        $userId = $this->userContext->getUserType() === UserContextInterface::USER_TYPE_ADMIN
            ? (int) $this->userContext->getUserId()
            : 0;
        if ($userId <= 0) {
            return '';
        }

        $boxes = '';
        foreach (self::KINDS as $kind => $look) {
            if (!$this->authorization->isAllowed(RefundNoticeStore::RESOURCES[$kind])) {
                continue;
            }
            $unread = $this->unread($userId, $kind);
            if ($unread !== []) {
                $boxes .= '<div class="message ' . $look . '">' . $this->box($kind, $unread) . '</div>';
            }
        }

        return $boxes === '' ? '' : '<div class="messages ledger-direct-refund-notices">' . $boxes . '</div>';
    }

    /**
     * The inside of one kind's box
     *
     * @param string $kind
     * @param array $unread RefundNoticeStore::unread(), newest first
     * @return string HTML
     */
    private function box(string $kind, array $unread): string
    {
        $count = count($unread);
        $shown = array_slice($unread, 0, self::SHOWN);
        $lines = [$this->escape($this->heading($kind, $count))];
        foreach ($shown as $notice) {
            $lines[] = $this->escape($notice['text']);
        }
        if ($count > self::SHOWN) {
            // Each chain reads at most MAX_UNREAD; past that the count is a floor.
            $perChain = array_count_values(array_column($unread, 'chain'));
            $lines[] = $this->escape((string) (max($perChain) >= RefundNoticeStore::MAX_UNREAD
                ? __('And many more.')
                : __('And %1 more.', $count - self::SHOWN)));
        }

        return implode('<br>', $lines) . $this->markReadForm($kind, $shown);
    }

    /**
     * The first line, for this many notices, in the user's language (the notices are English)
     *
     * @param string $kind
     * @param int $count
     * @return string plain text
     */
    private function heading(string $kind, int $count): string
    {
        if ($kind === RefundNoticeStore::KIND_FINDING) {
            return (string) ($count === 1
                ? __('LedgerDirect has a finding on a refund that you have not marked read:')
                : __('LedgerDirect has findings on refunds that you have not marked read:'));
        }

        return (string) ($count === 1
            ? __('A refund was created to a destination entered by hand:')
            : __('Refunds were created to destinations entered by hand:'));
    }

    /**
     * A button that marks what the box shows read for this user (Controller\Adminhtml\Notice\Read)
     *
     * The ids of the notices shown, per chain, and nothing else: the ones only counted stay unread
     * and move up into the box, and so does one that arrives later, also one whose id is lower
     * because it was committed after the page was drawn.
     *
     * @param string $kind
     * @param array $shown the notices the box writes out
     * @return string HTML
     */
    private function markReadForm(string $kind, array $shown): string
    {
        $fields = [
            'form_key' => $this->formKey->getFormKey(),
            'kind' => $kind,
        ];
        foreach ($shown as $notice) {
            $name = 'ids[' . $notice['chain'] . ']';
            $fields[$name] = isset($fields[$name]) ? $fields[$name] . ',' . $notice['id'] : (string) $notice['id'];
        }

        $html = '<form method="post" action="'
            . $this->escaper->escapeUrl($this->url->getUrl('ledgerdirect/notice/read')) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . $this->escaper->escapeHtmlAttr($name)
                . '" value="' . $this->escaper->escapeHtmlAttr($value) . '">';
        }

        return $html . '<button type="submit" class="action-secondary">'
            . $this->escape((string) __('Mark as read')) . '</button></form>';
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
     * The user's unread notices of a kind on both chains, newest first
     *
     * None when the tables cannot be read.
     *
     * @param int $userId
     * @param string $kind
     * @return array<int, array{chain: string, id: int, text: string, created_at: int}>
     */
    private function unread(int $userId, string $kind): array
    {
        try {
            return $this->notices->unread($userId, $kind);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refund notices could not be read', [
                'kind' => $kind,
                'exception' => $error->getMessage(),
            ]);

            return [];
        }
    }
}
