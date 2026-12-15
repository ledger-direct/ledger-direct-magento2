<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundInputException;
use Magento\Framework\Phrase;

/**
 * The admin's refund form, read as the core's request wants it (LD-0092)
 *
 * The fields of this release: what is paid back, how much, a reason, and whether the customer paid
 * from a wallet of their own; the refund goes to the account the payment came from, so no field
 * names a destination. A choice counts only as one of its exact words, anything else as no choice;
 * a list where text belongs is refused, never cast. Only the amount of the chosen way is kept: the
 * review carries on exactly what was checked, the body Shopware's dialog sends.
 */
class RefundForm
{
    public const FIELDS = ['purpose', 'amount_mode', 'amount', 'fiat_amount', 'reason', 'own_wallet'];

    public const MODE_FIAT = 'fiat';

    public const MODE_ASSET = 'asset';

    public const MODE_EVERYTHING = 'everything';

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
        $answer = $this->choice($posted, 'own_wallet', [self::OWN_WALLET, self::UNKNOWN]);
        $values = ['purpose' => (string) $purpose, 'amount_mode' => (string) $mode, 'amount' => '',
            'fiat_amount' => '', 'reason' => '', 'own_wallet' => (string) $answer];
        $typed = [
            'purpose' => $purpose,
            'amount' => null,
            'fiatAmount' => null,
            'everything' => $mode === self::MODE_EVERYTHING,
            'ownWalletConfirmed' => $answer === self::OWN_WALLET,
            'reason' => null,
        ];
        $problems = [];

        $texts = match ($mode) {
            self::MODE_ASSET => ['amount' => 'amount'],
            self::MODE_FIAT => ['fiat_amount' => 'fiatAmount'],
            default => [],
        } + ['reason' => 'reason'];
        foreach ($texts as $field => $key) {
            $values[$field] = is_string($posted[$field] ?? null) ? $posted[$field] : '';
            try {
                $typed[$key] = $this->input->text($posted[$field] ?? null, $field);
            } catch (RefundInputException $refusal) {
                $problems[] = $field === 'reason'
                    ? __('The reason has characters the refund record cannot hold.')
                    : __('The amount cannot be read. Use digits and a point as decimal separator, '
                        . 'with no more decimal places than the asset has.');
            }
        }

        if ($purpose === null) {
            $problems[] = __('Choose what is paid back.');
        }
        if ($mode === null) {
            $problems[] = __('Choose how much is paid back.');
        }
        if ($answer === null) {
            $problems[] = __('Answer whether the customer paid from a wallet of their own.');
        }

        return ['values' => $values, 'typed' => $typed, 'problems' => $problems];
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
