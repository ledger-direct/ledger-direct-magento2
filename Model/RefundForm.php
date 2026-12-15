<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Magento\Framework\Phrase;

/**
 * The admin's refund form, read as the core's request wants it (LD-0092)
 *
 * What is paid back, how much, a reason, and where to: the account the payment came from, or an
 * address the customer named with its destination tag, typed twice. Nothing is chosen for the
 * merchant, and nothing of the payment fills in a destination.
 *
 * - **Typed values stay text** (LD-0092): address and tags go on as typed, and the core reads and
 *   compares them. A choice counts only as one of its exact words, anything else as no choice; a
 *   list where text belongs is refused, never cast.
 * - **The account the payment came from takes no typed destination** (LD-0050): with it, address
 *   and tags are not passed on, whatever the fields still hold. A named address without one is a
 *   problem with the form: passed on blank, the refund would go to the sender.
 * - **The question whether a destination without a tag is the customer's own wallet** is asked
 *   about the sender, and about a named address only where both tag fields are empty, each with
 *   its own field and wording. Where it does not apply, it is not asked and nobody vouches.
 * - Only what applies is kept: the amount of the chosen way, the destination of the chosen kind,
 *   the answer to the question that was asked. The review carries on exactly what was checked.
 */
class RefundForm
{
    public const FIELDS = ['purpose', 'amount_mode', 'amount', 'fiat_amount', 'reason', 'destination_mode',
        'destination', 'destination_tag', 'destination_tag_repeat', 'own_wallet', 'own_wallet_named'];

    public const MODE_FIAT = 'fiat';

    public const MODE_ASSET = 'asset';

    public const MODE_EVERYTHING = 'everything';

    public const TO_SENDER = 'sender';

    public const TO_NAMED = 'named';

    public const OWN_WALLET = 'confirmed';

    public const UNKNOWN = 'unknown';

    /**
     * @var RefundInput
     */
    private RefundInput $input;

    /**
     * @param RefundInput $input
     */
    public function __construct(RefundInput $input)
    {
        $this->input = $input;
    }

    /**
     * The form as posted: its values to show again, the typed values of the request, the problems
     *
     * @param array $posted the posted form
     * @return array{values: array<string, string>, typed: array<string, mixed>, problems: list<Phrase>}
     */
    public function read(array $posted): array
    {
        $purpose = $this->choice($posted, 'purpose', Refund::PURPOSES);
        $mode = $this->choice($posted, 'amount_mode', [self::MODE_FIAT, self::MODE_ASSET, self::MODE_EVERYTHING]);
        $to = $this->choice($posted, 'destination_mode', [self::TO_SENDER, self::TO_NAMED]);
        $values = array_merge(array_fill_keys(self::FIELDS, ''), ['purpose' => (string) $purpose,
            'amount_mode' => (string) $mode, 'destination_mode' => (string) $to]);
        $typed = [
            'purpose' => $purpose,
            'amount' => null,
            'fiatAmount' => null,
            'everything' => $mode === self::MODE_EVERYTHING,
            'destination' => null,
            'destinationTag' => null,
            'destinationTagRepeat' => null,
            'ownWalletConfirmed' => false,
            'reason' => null,
        ];
        $problems = [];

        $texts = match ($mode) {
            self::MODE_ASSET => ['amount' => 'amount'],
            self::MODE_FIAT => ['fiat_amount' => 'fiatAmount'],
            default => [],
        } + ['reason' => 'reason'] + ($to !== self::TO_NAMED ? [] : [
            'destination' => 'destination',
            'destination_tag' => 'destinationTag',
            'destination_tag_repeat' => 'destinationTagRepeat',
        ]);
        foreach ($texts as $field => $key) {
            $values[$field] = is_string($posted[$field] ?? null) ? $posted[$field] : '';
            try {
                $typed[$key] = $this->input->text($posted[$field] ?? null, $field);
            } catch (RefundInputException $refusal) {
                // Keyed by field, so the two tag fields name their problem once.
                $field = $field === 'destination_tag_repeat' ? 'destination_tag' : $field;
                $problems[$field] = $this->unreadable($field);
            }
        }

        if ($purpose === null) {
            $problems[] = __('Choose what is paid back.');
        }
        if ($mode === null) {
            $problems[] = __('Choose how much is paid back.');
        }
        if ($to === null) {
            $problems[] = __('Choose where the refund is paid back to.');
        }
        if ($to === self::TO_NAMED && $typed['destination'] === null && !isset($problems['destination'])) {
            $problems[] = __('Enter the address the customer named.');
        }

        $question = $this->question($to, $values);
        if ($question !== null) {
            $answer = $this->choice($posted, $question, [self::OWN_WALLET, self::UNKNOWN]);
            $values[$question] = (string) $answer;
            $typed['ownWalletConfirmed'] = $answer === self::OWN_WALLET;
            if ($answer === null) {
                $problems[] = $question === 'own_wallet'
                    ? __('Answer whether the customer paid from a wallet of their own.')
                    : __('Answer whether the customer named this address as a wallet of their own that needs '
                        . 'no destination tag.');
            }
        }

        return ['values' => $values, 'typed' => $typed, 'problems' => array_values($problems)];
    }

    /**
     * Whether a tag was typed for a named address, in either field: text of only blanks is none
     *
     * @param array $values read()['values']
     * @return bool
     */
    public function tagTyped(array $values): bool
    {
        return ($values['destination_mode'] ?? '') === self::TO_NAMED
            && (trim($values['destination_tag'] ?? '') !== '' || trim($values['destination_tag_repeat'] ?? '') !== '');
    }

    /**
     * The field of the question whether a destination without a tag is the customer's own wallet
     *
     * The one about the sender is own_wallet, the one about a named address without a tag
     * own_wallet_named; null where none is asked.
     *
     * @param string|null $to the chosen destination
     * @param array $values read()['values']
     * @return string|null
     */
    public function question(?string $to, array $values): ?string
    {
        return match (true) {
            $to === self::TO_SENDER => 'own_wallet',
            $to === self::TO_NAMED && !$this->tagTyped($values) => 'own_wallet_named',
            default => null,
        };
    }

    /**
     * What is wrong with a field whose value is no text the refund record can hold
     *
     * @param string $field
     * @return Phrase
     */
    private function unreadable(string $field): Phrase
    {
        return match ($field) {
            'reason' => __('The reason has characters the refund record cannot hold.'),
            'destination' => __('The address has characters the refund record cannot hold.'),
            'destination_tag' => __('The destination tag has characters the refund record cannot hold.'),
            default => __('The amount cannot be read. Use digits and a point as decimal separator, '
                . 'with no more decimal places than the asset has.'),
        };
    }

    /**
     * One of the words, exactly as posted; null for anything else
     *
     * @param array $posted
     * @param string $field
     * @param string[] $words
     * @return string|null
     */
    private function choice(array $posted, string $field, array $words): ?string
    {
        $value = $posted[$field] ?? null;

        return in_array($value, $words, true) ? $value : null;
    }
}
