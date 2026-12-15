<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model;

use Hardcastle\LedgerDirect\Model\RefundDraft;
use Magento\Backend\Model\Session;
use Magento\Framework\Session\SessionManager;
use Magento\Framework\Session\Storage;
use PHPUnit\Framework\TestCase;

/**
 * The drafts of the refund form: one per order and payment, read once, and only a few per session
 */
class RefundDraftTest extends TestCase
{
    private Session $session;

    private RefundDraft $draft;

    protected function setUp(): void
    {
        $this->session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SessionManager::class, 'storage'))->setValue($this->session, new Storage());
        $this->draft = new RefundDraft($this->session);
    }

    /**
     * A second tab that keeps a draft for another payment leaves the first one as it was
     */
    public function testADraftIsKeptPerOrderAndPayment(): void
    {
        $this->draft->keep('42', 'A', ['reason' => 'first']);
        $this->draft->keep('42', 'B', ['reason' => 'second']);
        $this->draft->keep('43', 'A', ['reason' => 'third']);

        $this->assertSame(['reason' => 'first'], $this->draft->take('42', 'A'));
        $this->assertSame(['reason' => 'second'], $this->draft->take('42', 'B'));
        $this->assertSame(['reason' => 'third'], $this->draft->take('43', 'A'));

        // The same payment again: the newer draft takes the place of the older one.
        $this->draft->keep('42', 'A', ['reason' => 'old']);
        $this->draft->keep('42', 'A', ['reason' => 'new']);
        $this->assertSame(['reason' => 'new'], $this->draft->take('42', 'A'));
        $this->assertSame([], $this->draft->take('42', 'A'));
    }

    /**
     * Taking a draft removes that one only, and it is gone after one read; a field the form does
     * not have, or a value that is not text, does not come back
     */
    public function testTakeRemovesOnlyTheMatchingDraftOnce(): void
    {
        $this->draft->keep('42', 'A', ['reason' => 'first', 'purpose' => ['order_refund'], 'other' => 'x']);
        $this->draft->keep('42', 'B', ['reason' => 'second']);

        $this->assertSame([], $this->draft->take('42', 'C'));
        $this->assertSame(['reason' => 'first'], $this->draft->take('42', 'A'));
        $this->assertSame([], $this->draft->take('42', 'A'));
        $this->assertSame(['reason' => 'second'], $this->draft->take('42', 'B'));
        $this->assertSame([], $this->draft->take('42', 'B'));
    }

    /**
     * Drafts whose redirect was never followed do not pile up: the oldest goes first
     */
    public function testASessionKeepsOnlyTheNewestDrafts(): void
    {
        for ($payment = 0; $payment <= RefundDraft::MAX_DRAFTS; $payment++) {
            $this->draft->keep('42', (string) $payment, ['reason' => (string) $payment]);
        }
        $kept = $this->session->getData('ledger_direct_refund_drafts');

        $this->assertCount(RefundDraft::MAX_DRAFTS, $kept);
        $this->assertSame([], $this->draft->take('42', '0'));
        $this->assertSame(['reason' => '1'], $this->draft->take('42', '1'));
        $this->assertSame(
            ['reason' => (string) RefundDraft::MAX_DRAFTS],
            $this->draft->take('42', (string) RefundDraft::MAX_DRAFTS)
        );

        // A draft kept again counts as new: it outlives those kept before it.
        $this->draft->keep('42', '2', ['reason' => 'again']);
        $this->draft->keep('42', 'x', ['reason' => 'x']);
        $this->draft->keep('42', 'y', ['reason' => 'y']);
        $this->draft->keep('42', 'z', ['reason' => 'z']);
        $this->assertSame([], $this->draft->take('42', '3'));
        $this->assertSame(['reason' => 'again'], $this->draft->take('42', '2'));
    }

    /**
     * A session that holds something else under the key, or a draft that is no list, reads as no
     * draft
     */
    public function testWhatIsNoDraftReadsAsNone(): void
    {
        $this->session->setData('ledger_direct_refund_drafts', 'garbage');
        $this->assertSame([], $this->draft->take('42', 'A'));

        $this->session->setData('ledger_direct_refund_drafts', ['42 A' => 'garbage']);
        $this->assertSame([], $this->draft->take('42', 'A'));
        $this->assertSame([], $this->session->getData('ledger_direct_refund_drafts'));
    }
}
