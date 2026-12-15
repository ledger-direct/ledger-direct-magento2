<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Block\Adminhtml\Refund;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Model\RefundForm;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * The pages "Pay back a payment": the form (refund/new) and the review (refund/preview)
 *
 * What they show comes from the controller as `view`: the order, the payment, the form's values,
 * the problems with the form and the core's preview. What the review makes of the preview follows
 * the refund dialog of the Shopware plugin, rule for rule (LD-0050):
 *
 * - **A named destination is compared, not assumed.** It is shown large as the core read it, and
 *   only where the core read it as the address the customer named, with the tag that was typed,
 *   and nothing else stands in the way; a request that named one is created only from that view.
 * - **A tag the core could not read is a mistake to correct**, never "no tag": the question about
 *   a wallet without a tag is not listed next to it.
 * - **The merchant's answer is shown where it counts**: where the core asks for it, or where it
 *   vouches, in the wording of the destination it was about.
 * - **A refusal says what to ask the customer for**, and where that is an address, leads back to
 *   the form with an address the customer named chosen and its fields empty.
 */
class Page extends Template
{
    /**
     * @var UrlInterface
     */
    private UrlInterface $backendUrl;

    /**
     * @var FormKey
     */
    private FormKey $formKey;

    /**
     * @var RefundNoticeText
     */
    private RefundNoticeText $notices;

    /**
     * @var Presenter
     */
    private Presenter $presenter;

    /**
     * @var RefundForm
     */
    private RefundForm $form;

    /**
     * @param Context $context
     * @param UrlInterface $backendUrl
     * @param FormKey $formKey
     * @param RefundNoticeText $notices
     * @param Presenter $presenter
     * @param RefundForm $form
     * @param array $data
     */
    public function __construct(
        Context $context,
        UrlInterface $backendUrl,
        FormKey $formKey,
        RefundNoticeText $notices,
        Presenter $presenter,
        RefundForm $form,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->backendUrl = $backendUrl;
        $this->formKey = $formKey;
        $this->notices = $notices;
        $this->presenter = $presenter;
        $this->form = $form;
    }

    /**
     * What the page shows
     *
     * @return array
     */
    public function view(): array
    {
        return (array) $this->getData('view');
    }

    /**
     * Where a form of the page posts to: preview, create, or new for the way back
     *
     * @param string $action
     * @return string
     */
    public function refundUrl(string $action): string
    {
        return $this->backendUrl->getUrl('ledgerdirect/refund/' . $action, []);
    }

    /**
     * The order's LedgerDirect tab
     *
     * @return string
     */
    public function orderUrl(): string
    {
        return $this->backendUrl->getUrl('sales/order/view', [
            'order_id' => $this->view()['orderId'],
            'active_tab' => ReceivedPayments::TAB,
        ]);
    }

    /**
     * The form key the page's forms send
     *
     * @return string
     */
    public function formKey(): string
    {
        return (string) $this->formKey->getFormKey();
    }

    /**
     * What the review carries on, to "Create" and back to the form: exactly the checked values
     *
     * @return array<string, string>
     */
    public function reviewed(): array
    {
        $view = $this->view();

        return ['order_id' => $view['orderId'], 'source' => $view['payment']['hash']] + $view['values'];
    }

    /**
     * A purpose as the tab names it
     *
     * @param string $purpose
     * @return string
     */
    public function purpose(string $purpose): string
    {
        return $this->presenter->purpose($purpose);
    }

    /**
     * A notice of the core as a sentence
     *
     * @param RefundNotice $notice
     * @return string
     */
    public function notice(RefundNotice $notice): string
    {
        return $this->notices->text($notice->code, $notice->context);
    }

    /**
     * The checked request named a destination of the customer's
     *
     * @return bool
     */
    public function stated(): bool
    {
        return ($this->view()['values']['destination_mode'] ?? '') === RefundForm::TO_NAMED;
    }

    /**
     * A tag was typed for the named destination; then no question about a wallet was asked
     *
     * @return bool
     */
    public function tagTyped(): bool
    {
        return $this->stated() && $this->form->tagTyped($this->view()['values']);
    }

    /**
     * The merchant's answer to the question about a destination without a tag, where it was asked
     *
     * @return string RefundForm::OWN_WALLET, RefundForm::UNKNOWN, or '' where it was not asked
     */
    public function answer(): string
    {
        $values = $this->view()['values'];
        $question = $this->form->question($values['destination_mode'] ?: null, $values);

        return $question === null ? '' : (string) ($values[$question] ?? '');
    }

    /**
     * The merchant said "I don't know" where the core asked: nothing can be created from it
     *
     * @return bool
     */
    public function unknown(): bool
    {
        $preview = $this->preview();

        return $preview !== null && $preview->needsOwnWalletConfirmation && $this->answer() === RefundForm::UNKNOWN;
    }

    /**
     * The core asks for the merchant's word, or has it: the review shows the answer
     *
     * Not where a tag was typed: one the core could not read is a mistake to correct, not a
     * destination without one.
     *
     * @return bool
     */
    public function asksForChoice(): bool
    {
        $preview = $this->preview();

        return $preview !== null && !$this->tagTyped()
            && ($preview->needsOwnWalletConfirmation || $this->answer() === RefundForm::OWN_WALLET);
    }

    /**
     * What stands in the refund's way
     *
     * The missing confirmation is not listed where the answer is shown, nor next to a tag that could
     * not be read, which is the reason to fix.
     *
     * @return RefundNotice[]
     */
    public function blocking(): array
    {
        $preview = $this->preview();
        if ($preview === null) {
            return [];
        }

        $hide = $this->asksForChoice() || $preview->has(RefundNotice::TAG_INVALID)
            ? RefundNotice::CONFIRMATION_REQUIRED
            : null;

        return array_values(array_filter(
            $preview->blockers(),
            static fn (RefundNotice $notice): bool => $notice->code !== $hide
        ));
    }

    /**
     * What the merchant should know and that does not stand in the way
     *
     * @return RefundNotice[]
     */
    public function hints(): array
    {
        $preview = $this->preview();

        return $preview === null ? [] : array_values(array_filter(
            $preview->notices,
            static fn (RefundNotice $notice): bool => !$notice->blocks
        ));
    }

    /**
     * The destination the core read from what the customer named
     *
     * Null where it read none, and where a tag was typed and it read no tag: that is a tag to
     * correct, not "no tag".
     *
     * @return array|null `account`, and `tag` as text or null
     */
    public function statedDestination(): ?array
    {
        $preview = $this->preview();
        if (!$this->stated() || $preview === null || $preview->destination === null
            || $preview->destinationOrigin !== RefundDestination::ORIGIN_STATED
            || ($this->tagTyped() && $preview->destinationTag === null)) {
            return null;
        }

        return [
            'account' => $preview->destination,
            'tag' => $preview->destinationTag === null ? null : (string) $preview->destinationTag,
        ];
    }

    /**
     * Address and tag are shown large to compare with, where nothing else stands in the way
     *
     * @return bool
     */
    public function showCompare(): bool
    {
        return $this->statedDestination() !== null && $this->blocking() === [];
    }

    /**
     * What to ask the customer for where the destination cannot be used as it is
     *
     * With whether an address the customer names is the way; null where asking would mend nothing.
     *
     * @return array|null `text`, and `toNamed`
     */
    public function wayOut(): ?array
    {
        if ($this->preview() === null) {
            return null;
        }

        $shared = null;
        $tagRequired = false;
        foreach ($this->blocking() as $notice) {
            $shared ??= $notice->code === RefundNotice::SENDER_MAY_BE_SHARED ? $notice : null;
            $tagRequired = $tagRequired || $notice->code === RefundNotice::TAG_REQUIRED;
        }
        $stated = $this->stated();
        $unknown = $this->unknown();

        if ($shared !== null && $stated) {
            $sourceTag = $shared->context['source_tag'] ?? null;
            $sourceTag = is_scalar($sourceTag) ? (string) $sourceTag : '';
            $text = $sourceTag === ''
                ? __('This address is the account the payment came from. Ask the customer for the destination tag '
                    . 'that goes with it, or for another address.')
                : __('This address is the account the payment came from. Ask the customer for the destination tag '
                    . 'that goes with it (%1, the payment\'s source tag, may be it: ask, do not assume), or for '
                    . 'another address.', $sourceTag);
            $toNamed = false;
        } elseif ($shared !== null || ($unknown && !$stated)) {
            $text = __('Ask the customer for an address and a destination tag to pay back to, and enter both as an '
                . 'address the customer named.');
            $toNamed = true;
        } elseif ($stated && ($unknown || $tagRequired)) {
            $text = __('Ask the customer for the destination tag of this address.');
            $toNamed = false;
        } else {
            return null;
        }

        return [
            'text' => ($unknown ? __('No refund is created now.') . ' ' : '') . $text,
            'toNamed' => $toNamed,
        ];
    }

    /**
     * The checked request may be created as it is
     *
     * The core allows it and, where it named a destination, that destination was shown to compare.
     *
     * @return bool
     */
    public function canCreate(): bool
    {
        $preview = $this->preview();

        return $preview !== null && $preview->isAllowed()
            && ($this->view()['problems'] ?? []) === []
            && (!$this->stated() || $this->showCompare());
    }

    /**
     * The question about a destination without a tag and its answers
     *
     * About the sender, or about the address the customer named.
     *
     * @return array `question`, `why`, `confirmed` and `unknown`
     */
    public function choiceTexts(): array
    {
        return $this->stated() ? [
            'question' => (string) __('Did the customer name this address as a wallet of their own that needs no '
                . 'destination tag?'),
            'why' => (string) __('This refund has no destination tag. If the address belongs to an exchange, the '
                . 'money would arrive there and belong to nobody. Your answer is recorded with your name.'),
            'confirmed' => (string) __('Yes, the customer said explicitly: their own wallet, no tag needed'),
            'unknown' => (string) __('I don\'t know'),
        ] : [
            'question' => (string) __('Did the customer pay from a wallet of their own?'),
            'why' => (string) __('This refund has no destination tag. At an exchange the money would arrive and '
                . 'belong to nobody. Your answer is recorded with your name.'),
            'confirmed' => (string) __('Yes, the customer confirmed that it is their own wallet'),
            'unknown' => (string) __('I don\'t know'),
        ];
    }

    /**
     * What the way out carries back to the form
     *
     * The checked values with an address the customer named chosen, its fields empty and no answer.
     *
     * @return array<string, string>
     */
    public function toNamed(): array
    {
        return array_merge($this->reviewed(), [
            'destination_mode' => RefundForm::TO_NAMED,
            'destination' => '',
            'destination_tag' => '',
            'destination_tag_repeat' => '',
            'own_wallet' => '',
            'own_wallet_named' => '',
        ]);
    }

    /**
     * The core's preview, if there is one
     *
     * @return RefundPreview|null
     */
    private function preview(): ?RefundPreview
    {
        $preview = $this->view()['preview'] ?? null;

        return $preview instanceof RefundPreview ? $preview : null;
    }
}
