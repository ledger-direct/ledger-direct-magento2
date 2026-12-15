<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model;

use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use PHPUnit\Framework\TestCase;

/**
 * Every notice the core can give has a sentence of its own; one this version does not know is
 * named by its code
 */
class RefundNoticeTextTest extends TestCase
{
    public function testEveryCodeOfTheCoreHasASentence(): void
    {
        $texts = new RefundNoticeText();
        $codes = (new \ReflectionClass(RefundNotice::class))->getConstants();

        $this->assertGreaterThan(30, count($codes));
        $sentences = [];
        foreach ($codes as $code) {
            $text = $texts->text($code);
            $this->assertStringNotContainsString($code, $text, $code);
            $sentences[$text] = $code;
        }
        $this->assertCount(count($codes), $sentences, 'each code a sentence of its own');
    }

    public function testACodeThisVersionDoesNotKnowIsNamed(): void
    {
        $this->assertSame(
            'The request was not accepted (refund_on_the_moon).',
            (new RefundNoticeText())->text('refund_on_the_moon')
        );
    }

    /**
     * The core's data stays as it is inside the sentence; kinds of a notice have their own
     */
    public function testTheCoresDataAndKindsAreInTheSentence(): void
    {
        $texts = new RefundNoticeText();

        $this->assertSame(
            'The amount is more than can still go back from this payment (1.25).',
            $texts->text(RefundNotice::AMOUNT_EXCEEDS_REFUNDABLE, ['refundable' => '1.25'])
        );
        $this->assertStringContainsString('(4711)', $texts->text(RefundNotice::SENDER_MAY_BE_SHARED, [
            'reason' => 'source_tag', 'source_tag' => '4711',
        ]));
        $kinds = [];
        foreach (['requires_tag', 'source_tag', 'source_unreadable', 'other'] as $reason) {
            $kinds[] = $texts->text(RefundNotice::SENDER_MAY_BE_SHARED, ['reason' => $reason]);
        }
        foreach (['type', 'destination', 'tag', 'asset', 'other'] as $field) {
            $kinds[] = $texts->text(RefundNotice::TRANSACTION_MISMATCH, ['field' => $field]);
        }
        foreach (['not_a_tag', 'repetition_differs', 'tag_without_destination', 'other'] as $reason) {
            $kinds[] = $texts->text(RefundNotice::TAG_INVALID, ['reason' => $reason]);
        }
        $this->assertCount(13, array_unique($kinds));
        $this->assertSame(
            'The two entries of the destination tag differ.',
            $texts->text(RefundNotice::TAG_INVALID, ['reason' => 'repetition_differs'])
        );
        $this->assertStringContainsString(
            str_repeat('B', 64),
            $texts->text(RefundNotice::PAID_BEFORE, ['hash' => str_repeat('B', 64), 'amount' => '1', 'tag' => ''])
        );
        $this->assertSame(
            'The ledger refused that transaction ().',
            $texts->text(RefundNotice::TRANSACTION_FAILED, ['result' => ['tec']])
        );
    }
}
