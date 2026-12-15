<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Magento\Backend\Model\Session;

/**
 * What was typed into the refund form, kept in the admin's session for the way back to the form
 *
 * "Change" on the review and a refusal of "Create" both lead back to the form with what was typed,
 * never through the address. The values belong to one order and one payment and are read once: the
 * form opened afresh shows nothing chosen.
 */
class RefundDraft
{
    private const KEY = 'ledger_direct_refund_draft';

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
     * Keeps the form's values for the form of this order's payment
     *
     * @param string $orderId
     * @param string $source the payment's hash
     * @param array $values RefundForm::read()['values']
     * @return void
     */
    public function keep(string $orderId, string $source, array $values): void
    {
        $this->session->setData(self::KEY, ['for' => $orderId . ' ' . $source, 'values' => $values]);
    }

    /**
     * The values kept for this order's payment, once; nothing for any other
     *
     * @param string $orderId
     * @param string $source
     * @return array<string, string>
     */
    public function take(string $orderId, string $source): array
    {
        $draft = $this->session->getData(self::KEY, true);
        if (!is_array($draft) || ($draft['for'] ?? null) !== $orderId . ' ' . $source
            || !is_array($draft['values'] ?? null)) {
            return [];
        }

        return array_intersect_key(array_filter($draft['values'], 'is_string'), array_flip(RefundForm::FIELDS));
    }
}
