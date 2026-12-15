<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Magento\Backend\Model\Session;

/**
 * What was typed into the refund form, kept in the admin's session for the way back to the form
 *
 * "Change" on the review and a refusal of "Create" both lead back to the form with what was typed,
 * never through the address. A draft belongs to one order and one payment, so the form of another
 * payment, opened in a second tab meanwhile, neither shows nor takes it. Each is read once: the
 * form opened afresh shows nothing chosen. A session keeps a few drafts; the oldest goes first, so
 * those whose redirect was never followed do not pile up.
 */
class RefundDraft
{
    /**
     * The most drafts a session keeps
     */
    public const MAX_DRAFTS = 10;

    private const KEY = 'ledger_direct_refund_drafts';

    /**
     * @var Session
     */
    private Session $session;

    /**
     * @param Session $session
     */
    public function __construct(Session $session)
    {
        $this->session = $session;
    }

    /**
     * Keeps the form's values for the form of this order's payment, in place of an earlier one
     *
     * @param string $orderId
     * @param string $source the payment's hash
     * @param array $values RefundForm::read()['values']
     * @return void
     */
    public function keep(string $orderId, string $source, array $values): void
    {
        $drafts = $this->drafts();
        $key = $this->key($orderId, $source);
        unset($drafts[$key]);
        $drafts[$key] = $values;

        $this->session->setData(self::KEY, array_slice($drafts, -self::MAX_DRAFTS, null, true));
    }

    /**
     * The values kept for this order's payment, once; the drafts of other payments stay
     *
     * @param string $orderId
     * @param string $source
     * @return array<string, string>
     */
    public function take(string $orderId, string $source): array
    {
        $drafts = $this->drafts();
        $key = $this->key($orderId, $source);
        if (!array_key_exists($key, $drafts)) {
            return [];
        }

        $values = $drafts[$key];
        unset($drafts[$key]);
        $this->session->setData(self::KEY, $drafts);

        return is_array($values)
            ? array_intersect_key(array_filter($values, 'is_string'), array_flip(RefundForm::FIELDS))
            : [];
    }

    /**
     * The drafts in the session, oldest first
     *
     * @return array<string, mixed>
     */
    private function drafts(): array
    {
        $drafts = $this->session->getData(self::KEY);

        return is_array($drafts) ? $drafts : [];
    }

    /**
     * Which form a draft is for
     *
     * @param string $orderId
     * @param string $source
     * @return string
     */
    private function key(string $orderId, string $source): string
    {
        return $orderId . ' ' . $source;
    }
}
