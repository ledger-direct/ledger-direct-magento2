<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use RuntimeException;

/**
 * A refusal of RefundInput: the word the REST routes answer with, and the field it is about
 *
 * The message is the word; an entry point says it in its own way (REST: an HTTP code, the admin
 * pages: a sentence).
 */
class RefundInputException extends RuntimeException
{
    public const INVALID_REQUEST = 'invalid_request';
    public const USER_REQUIRED = 'user_required';
    public const USER_NAME_UNSUPPORTED = 'user_name_unsupported';
    public const ORDER_NOT_FOUND = 'order_not_found';
    public const REFUND_NOT_FOUND = 'refund_not_found';
    public const UNREADABLE_PAYMENT_RECORD = 'unreadable_payment_record';
    public const NO_PAYMENT_RECORD = 'no_payment_record';
    public const REFUNDS_NOT_SUPPORTED = 'refunds_not_supported';

    /**
     * @var string
     */
    private string $word;

    /**
     * @var string|null
     */
    private ?string $field;

    /**
     * @param string $word one of the constants
     * @param string|null $field the field a value was refused in, for INVALID_REQUEST
     */
    public function __construct(string $word, ?string $field = null)
    {
        parent::__construct($word);
        $this->word = $word;
        $this->field = $field;
    }

    /**
     * The word
     *
     * @return string
     */
    public function word(): string
    {
        return $this->word;
    }

    /**
     * The field a value was refused in; null where the refusal is about no field
     *
     * @return string|null
     */
    public function field(): ?string
    {
        return $this->field;
    }
}
