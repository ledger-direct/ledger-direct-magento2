<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Controller\Adminhtml\Refund;

use GuzzleHttp\Psr7\Response;
use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Block\Adminhtml\Refund\Page as PageBlock;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\Create;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\NewAction;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Refund\Preview;
use Hardcastle\LedgerDirect\Controller\Adminhtml\RefundPageAction;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\QrCode;
use Hardcastle\LedgerDirect\Model\RefundDraft;
use Hardcastle\LedgerDirect\Model\RefundForm;
use Hardcastle\LedgerDirect\Model\RefundNoticeText;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use Hardcastle\LedgerDirect\Tests\Mock\InMemoryRefundServices;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Session\SessionManager;
use Magento\Framework\Session\Storage;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Element\Template\Context as BlockContext;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Framework\ZendEscaper;
use Magento\Sales\Model\Order;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * "Refund" in the tab, the form, the review and "Create payment request": for whoever may edit
 * orders, nothing chosen in advance, the review carrying exactly what was checked, and the core
 * deciding again on "Create"
 */
class RefundPagesTest extends TestCase
{
    use Refunds;
    use InMemoryRefundServices;

    private const HASH = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    /** An address a customer names, neither the sender's nor the shop's */
    private const NAMED = 'rPT1Sjq2YGrBMTttX4GZHjKu9dyfzbpAYe';

    /** An account that requires a destination tag, as an exchange's does */
    private const EXCHANGE = 'rHb9CJAWyB4rj91VRWn96DkukG4bwdtyTh';

    private const TYPED = [
        'purpose' => 'order_refund',
        'amount_mode' => 'asset',
        'amount' => '1.25',
        'fiat_amount' => '',
        'reason' => '"><script>alert(1)</script>',
        'destination_mode' => 'sender',
        'destination' => '',
        'destination_tag' => '',
        'destination_tag_repeat' => '',
        'own_wallet' => 'confirmed',
        'own_wallet_named' => '',
    ];

    /** @var array<string, mixed> the request's parameters */
    private array $params = [];

    private bool $isPost = true;

    /** @var string[] */
    private array $rights = ['Magento_Sales::actions_view', 'Magento_Sales::actions_edit'];

    private string $user = 'clerk<a';

    /** @var array<int, array{0: string, 1: string}> */
    private array $messages = [];

    /** @var array{0: string, 1: array}|null */
    private ?array $path = null;

    private ?PageBlock $block = null;

    /** @var array<int, array{0: string, 1: RefundRequest}> what the facade was asked */
    private array $asked = [];

    private array $answer;

    private RefundPreview $preview;

    /** @var mixed what create() answers, or throws */
    private $created;

    private ?RefundFacade $facade = null;

    private RefundDraft $draft;

    private OrderPaymentService $orderPayments;

    protected function setUp(): void
    {
        $this->params = ['form_key' => 'fk', 'order_id' => '42', 'source' => self::HASH] + self::TYPED;
        $this->answer = self::answer(['order_refund' => '1.5']);
        $this->preview = self::preview([]);
        $this->created = self::aRefund(1, platformReference: '42');
        $session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SessionManager::class, 'storage'))->setValue($session, new Storage());
        $this->draft = new RefundDraft($session);

        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getGrandTotal')->willReturn(12.5);
        $this->orderPayments = $this->createStub(OrderPaymentService::class);
        $this->orderPayments->method('getOrderById')->willReturnCallback(
            static fn (int $id): Order => $id === 42 ? $order : throw new NoSuchEntityException(__('no such order'))
        );
        $this->orderPayments->method('readPaymentIntent')->willReturn(PaymentIntent::fromArray([
            'schema_version' => 1, 'type' => 'xrp-payment', 'chain' => 'XRPL', 'network' => 'testnet',
            'base_asset' => 'XRP', 'quote_currency' => 'EUR', 'pairing' => 'XRP/EUR', 'exchange_rate' => 8.3333,
            'amount_requested' => 1.5, 'destination_account' => self::$merchant, 'destination_tag' => 4711,
        ]));
        $this->orderPayments->method('syncAccount')->willReturn(OrderPaymentService::SYNC_DONE);
    }

    /**
     * The form opens by GET from the tab and takes "Change" by POST; the review and "Create" are
     * POSTs with the form key; all three for whoever may edit orders, nobody else
     */
    public function testEachPageIsForWhoeverMayEditOrders(): void
    {
        foreach ([NewAction::class, Preview::class, Create::class] as $class) {
            $controller = $this->controller($class);
            $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
            $this->assertNotInstanceOf(CsrfAwareActionInterface::class, $controller);
            $this->assertSame($class === NewAction::class, $controller instanceof HttpGetActionInterface);
            $this->assertSame('Magento_Sales::actions_edit', $class::ADMIN_RESOURCE);

            $this->rights = ['Magento_Sales::actions_view'];
            $this->assertFalse((new \ReflectionMethod($controller, '_isAllowed'))->invoke($controller), $class);
            $this->rights[] = 'Magento_Sales::actions_edit';
            $this->assertTrue((new \ReflectionMethod($controller, '_isAllowed'))->invoke($controller), $class);
        }
    }

    /**
     * Nothing is chosen in advance, also with what was typed for another payment kept; an amount in
     * the shop's currency only for a payment in the quoted asset
     */
    public function testTheFormOpensWithNothingChosen(): void
    {
        $this->isPost = false;
        $this->draft->keep('42', str_repeat('B', 64), self::TYPED);

        $this->controller(NewAction::class)->execute();
        $html = $this->render('form');

        $this->assertSame(array_fill_keys(RefundForm::FIELDS, ''), $this->block->view()['values']);
        // The other payment's form, open in another tab, keeps what was typed into it.
        $this->assertSame(self::TYPED, $this->draft->take('42', str_repeat('B', 64)));
        $this->assertStringNotContainsString('checked', $html);
        $this->assertStringContainsString('name="purpose" value="order_refund">', $html);
        $this->assertStringContainsString('name="fiat_amount"', $html);
        $this->assertStringContainsString('<code>' . self::$customer . '</code>', $html);
        $this->assertSame([], $this->asked);

        $this->answer['payments'][0]['quotedAsset'] = false;
        $this->controller(NewAction::class)->execute();
        $this->assertStringNotContainsString('name="fiat_amount"', $this->render('form'));

        $this->answer = self::answer([]);
        $this->controller(NewAction::class)->execute();
        $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);
        $this->assertSame([['notice', 'Nothing can be paid back from this payment now.']], $this->messages);
    }

    /**
     * The order is the one asked for, the payment one of its own
     */
    public function testAnOrderOrPaymentThatIsNotThereLeadsBack(): void
    {
        foreach ([NewAction::class, Preview::class, Create::class] as $class) {
            $this->params['order_id'] = '43';
            $this->messages = [];
            $this->controller($class)->execute();
            $this->assertSame(['sales/order/', []], $this->path);
            $this->assertSame([['error', 'The order no longer exists.']], $this->messages);

            $this->params['order_id'] = '42';
            foreach ([str_repeat('B', 64), [self::HASH]] as $source) {
                $this->params['source'] = $source;
                $this->messages = [];
                $this->controller($class)->execute();
                $this->assertSame(42, $this->path[1]['order_id']);
                $this->assertSame([['error', 'Nothing can be paid back from this payment now.']], $this->messages);
            }
            $this->params['source'] = self::HASH;
        }
        $this->assertSame([], $this->asked);
    }

    /**
     * The review asks the core with what applies to the account the payment came from only,
     * renders exactly the checked values into "Create", and "Create" asks the core for the very same
     * request
     */
    public function testTheReviewCarriesExactlyTheCheckedValuesToCreate(): void
    {
        // The sender takes no typed destination, whatever the fields still hold, and the answer about
        // a named address does not vouch for it; an amount of the way not chosen is no value.
        $this->params = array_merge($this->params, ['destination' => self::NAMED, 'destination_tag' => '7',
            'destination_tag_repeat' => '7', 'destinationTag' => '7', 'own_wallet' => 'unknown',
            'own_wallet_named' => 'confirmed', 'fiat_amount' => '9']);

        $this->controller(Preview::class)->execute();
        [$what, $checked] = $this->asked[0];

        $this->assertSame('preview', $what);
        $this->assertSame(
            [null, null, null, '1.25', null, false, false, self::TYPED['reason'], 'clerk<a', self::HASH, '42', '12.5'],
            [$checked->destination, $checked->destinationTag, $checked->destinationTagRepeat, $checked->amount,
                $checked->fiatAmount, $checked->everything, $checked->ownWalletConfirmed, $checked->reason,
                $checked->createdBy, $checked->sourceHash, $checked->platformReference, $checked->orderValue]
        );

        $this->preview = self::preview([], needsConfirmation: false);
        $this->params = array_merge($this->params, ['own_wallet' => 'confirmed']);
        $this->controller(Preview::class)->execute();
        $checked = $this->asked[1][1];
        $this->assertTrue($checked->ownWalletConfirmed);
        $this->assertNull($checked->destination);

        $this->params = $this->hiddenFields($this->render('review'), 'create');
        $this->assertSame(['form_key' => 'fk', 'order_id' => '42', 'source' => self::HASH] + self::TYPED, $this->params);

        $this->controller(Create::class)->execute();

        $this->assertSame('create', $this->asked[2][0]);
        $this->assertEquals($checked, $this->asked[2][1]);
        $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);
        $this->assertSame([['success',
            'The refund is created. Sign its payment request in the wallet of your receiving account.']], $this->messages);
    }

    /**
     * What was typed and who asks are escaped everywhere the review shows them
     */
    public function testTheReviewEscapesWhatWasTypedAndWhoAsks(): void
    {
        $this->preview = self::preview([new RefundNotice(RefundNotice::PAID_BEFORE, false, ['hash' => '<b>'])]);

        $this->controller(Preview::class)->execute();
        $html = $this->render('review');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('clerk<a', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('clerk&lt;a', $html);
        $this->assertStringContainsString('Reason: &quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('name="reason" value="&quot;&gt;&lt;script&gt;alert&#x28;1&#x29;&lt;&#x2F;script&gt;"', $html);
        $this->assertStringContainsString('data-ld-notice="paid_before"', $html);

        // The review stores nothing: the form opened next shows nothing chosen.
        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $this->assertSame(array_fill_keys(RefundForm::FIELDS, ''), $this->block->view()['values']);
    }

    /**
     * What stands in the way says what to ask the customer for, and there is no "Create": a shared
     * sender as an error; "I don't know" as the answer it is, not as an error
     */
    public function testARefusedPreviewOffersNoCreateAndSaysWhatToDo(): void
    {
        $cases = [
            'shared' => [[new RefundNotice(RefundNotice::SENDER_MAY_BE_SHARED, true, ['reason' => 'source_tag', 'source_tag' => 9])], false],
            'not confirmed' => [[new RefundNotice(RefundNotice::CONFIRMATION_REQUIRED, true)], true],
        ];
        $this->params['own_wallet'] = 'unknown';
        foreach ($cases as $case => [$notices, $needsConfirmation]) {
            $this->preview = self::preview($notices, needsConfirmation: $needsConfirmation);
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertSame(!$needsConfirmation, str_contains($html, 'class="message message-error"'), $case);
            $this->assertSame($needsConfirmation, str_contains($html, 'data-ld-review-answer'), $case);
            $this->assertStringContainsString('data-ld-way-out>', $html, $case);
            $this->assertStringContainsString('data-ld-refund-to-named', $html, $case);
            $this->assertStringContainsString('data-ld-refund-change', $html, $case);
            $this->assertStringNotContainsString('data-ld-refund-create', $html, $case);
        }
        $this->assertStringContainsString('No refund is created now. Ask the customer for an address', $html);
        $this->assertFalse($this->asked[1][1]->ownWalletConfirmed);
    }

    /**
     * A choice is one of its exact words, and a list is never text: the review names what is
     * missing and asks the core nothing; "Create" leads back to the form
     */
    public function testAFormWithoutItsChoicesAsksNothing(): void
    {
        $this->params = ['purpose' => ['order_refund'], 'amount_mode' => 'Asset', 'reason' => ['x']]
            + $this->params;
        unset($this->params['own_wallet']);
        $expected = [
            'The reason has characters the refund record cannot hold.',
            'Choose what is paid back.',
            'Choose how much is paid back.',
            'Answer whether the customer paid from a wallet of their own.',
        ];

        $this->controller(Preview::class)->execute();
        $this->assertSame($expected, array_map('strval', $this->block->view()['problems']));
        $this->assertStringNotContainsString('data-ld-refund-create', $this->render('review'));

        $this->controller(Create::class)->execute();
        $this->assertSame(array_map(static fn (string $text): array => ['error', $text], $expected), $this->messages);
        $this->assertSame(['ledgerdirect/refund/new', ['order_id' => '42', 'source' => self::HASH]], $this->path);
        $this->assertSame([], $this->asked);
    }

    /**
     * A name the refund record cannot hold is refused before anything is asked (LD-0103); the
     * form, which records nothing, stays open
     */
    public function testANameTheRecordCannotHoldIsRefusedBeforeAnythingIsAsked(): void
    {
        $this->user = "clerk \u{1F98A}";
        foreach ([Preview::class, Create::class] as $class) {
            $this->messages = [];
            $this->controller($class)->execute();
            $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);
            $this->assertStringStartsWith('Your user name has characters', $this->messages[0][1]);
        }
        $this->assertSame([], $this->asked);

        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $this->assertNotNull($this->block);
    }

    /**
     * Refused, back to the form with the core's reasons and what was typed, once; the same refund
     * again, to the tab; failed, back to the form
     */
    public function testCreateSaysWhatCameOfIt(): void
    {
        $this->created = new RefundRefusedException([
            new RefundNotice(RefundNotice::AMOUNT_EXCEEDS_REFUNDABLE, true, ['refundable' => '1']),
        ]);
        $this->controller(Create::class)->execute();
        $this->assertSame([['error', 'The amount is more than can still go back from this payment (1).']], $this->messages);
        $this->assertSame(['ledgerdirect/refund/new', ['order_id' => '42', 'source' => self::HASH]], $this->path);

        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $this->assertSame(self::TYPED, $this->block->view()['values']);
        $this->controller(NewAction::class)->execute();
        $this->assertSame(array_fill_keys(RefundForm::FIELDS, ''), $this->block->view()['values']);

        // Kept, and the payment had nothing left for a moment: the values are gone all the same.
        $this->isPost = true;
        $this->controller(Create::class)->execute();
        $this->isPost = false;
        $limits = $this->answer;
        $this->answer = self::answer([]);
        $this->controller(NewAction::class)->execute();
        $this->answer = $limits;
        $this->controller(NewAction::class)->execute();
        $this->assertSame(array_fill_keys(RefundForm::FIELDS, ''), $this->block->view()['values']);

        $this->isPost = true;
        $this->messages = [];
        $this->created = new RefundRefusedException([new RefundNotice(RefundNotice::DUPLICATE_OPEN_REFUND, true)]);
        $this->controller(Create::class)->execute();
        $this->assertSame([['notice', 'An open refund with the same destination, tag and amount exists already.']], $this->messages);
        $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);

        $this->messages = [];
        $this->created = new RuntimeException('deadlock');
        $this->controller(Create::class)->execute();
        $this->assertSame([['error', 'The refund could not be created. Try again in a moment.']], $this->messages);
        $this->assertSame('ledgerdirect/refund/new', $this->path[0]);
    }

    /**
     * "Change" keeps the checked values for the form of this payment, which shows them once
     */
    public function testChangeLeadsBackToTheFormWithTheCheckedValues(): void
    {
        $this->controller(NewAction::class)->execute();
        $this->assertSame(['ledgerdirect/refund/new', ['order_id' => '42', 'source' => self::HASH]], $this->path);
        $this->assertNull($this->block);

        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $this->assertSame(self::TYPED, $this->block->view()['values']);
        $html = $this->render('form');
        $this->assertSame(4, substr_count($html, ' checked'));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;</textarea>', $html);
    }

    /**
     * "Create" is no promise of the review: a request the review would have refused, posted all the
     * same, is refused by the core and no refund exists; answered, the same form creates one
     */
    public function testACreateTheReviewWouldHaveRefusedIsRefusedByTheCore(): void
    {
        $refunds = $this->theCore();
        $this->params['own_wallet'] = 'unknown';

        $this->controller(Preview::class)->execute();
        $preview = $this->block->view()['preview'];
        $this->assertSame([RefundNotice::CONFIRMATION_REQUIRED], array_map(
            static fn (RefundNotice $notice): string => $notice->code,
            $preview->blockers()
        ));
        $this->assertStringNotContainsString('data-ld-refund-create', $this->render('review'));

        $this->controller(Create::class)->execute();

        $this->assertSame(['ledgerdirect/refund/new', ['order_id' => '42', 'source' => self::HASH]], $this->path);
        $this->assertSame([['error', 'Without a destination tag the refund needs your confirmation that the '
            . 'customer paid from a wallet of their own.']], $this->messages);
        $this->assertSame([], $refunds->findBySource('testnet', self::HASH));

        $this->params['own_wallet'] = 'confirmed';
        $this->messages = [];
        $this->controller(Create::class)->execute();

        $created = $refunds->findBySource('testnet', self::HASH);
        $this->assertCount(1, $created);
        $this->assertSame(['clerk<a', self::$customer, null, '1.25'], [$created[0]->createdBy,
            $created[0]->destination->account, $created[0]->destination->tag, $created[0]->amount->value]);
        $this->assertSame('success', $this->messages[0][0]);
    }

    /**
     * The form offers both destinations with neither chosen and nothing of the payment in the
     * fields of a named one; each destination has its own question about a wallet without a tag
     */
    public function testTheFormOffersBothDestinationsWithNothingOfThePaymentFilledIn(): void
    {
        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $html = $this->render('form');

        $this->assertStringContainsString('name="destination_mode" value="sender">', $html);
        $this->assertStringContainsString('name="destination_mode" value="named">', $html);
        foreach (['destination', 'destination_tag', 'destination_tag_repeat'] as $field) {
            $this->assertSame([''], $this->inputValues($html, $field), $field);
        }
        $this->assertStringContainsString('data-ld-question="own_wallet"', $html);
        $this->assertStringContainsString('data-ld-question="own_wallet_named"', $html);
        $this->assertStringContainsString(
            'Did the customer name this address as a wallet of their own that needs no destination tag?',
            $html
        );
        $this->assertStringNotContainsString('checked', $html);
    }

    /**
     * A named address and its tags go to the core as typed, the tag twice, and an answer about a
     * wallet without a tag vouches for nothing where a tag was typed; the review carries exactly
     * that on to "Create", which asks for the very same request
     */
    public function testANamedDestinationGoesOnAsTyped(): void
    {
        $this->params = array_merge($this->params, ['destination_mode' => 'named', 'destination' => ' ' . self::NAMED . ' ',
            'destination_tag' => ' 0042', 'destination_tag_repeat' => '42 ', 'own_wallet_named' => 'confirmed']);
        $this->preview = self::preview([], self::NAMED, 42, RefundDestination::ORIGIN_STATED, false);

        $this->controller(Preview::class)->execute();
        $checked = $this->asked[0][1];
        $this->assertSame(
            [' ' . self::NAMED . ' ', ' 0042', '42 ', false],
            [$checked->destination, $checked->destinationTag, $checked->destinationTagRepeat, $checked->ownWalletConfirmed]
        );

        $hidden = $this->hiddenFields($this->render('review'), 'create');
        $this->assertSame(
            ['named', ' ' . self::NAMED . ' ', ' 0042', '42 ', '', ''],
            [$hidden['destination_mode'], $hidden['destination'], $hidden['destination_tag'],
                $hidden['destination_tag_repeat'], $hidden['own_wallet'], $hidden['own_wallet_named']]
        );

        $this->params = $hidden;
        $this->controller(Create::class)->execute();
        $this->assertEquals($checked, $this->asked[1][1]);
    }

    /**
     * The question about a wallet without a tag is required about the sender, and about a named
     * address only where both tag fields are empty, each in its own field: the answer to the other
     * one vouches for nothing. A destination has to be chosen, and a named one needs an address:
     * passed on blank, the core would pay the sender back.
     */
    public function testTheOwnWalletQuestionIsRequiredOnlyWhereItApplies(): void
    {
        $named = ['destination_mode' => 'named', 'destination' => self::NAMED, 'own_wallet' => 'confirmed'];
        $fox = "\u{1F98A}";
        $cases = [
            'sender, unanswered' => [['own_wallet' => '', 'own_wallet_named' => 'confirmed'],
                ['Answer whether the customer paid from a wallet of their own.']],
            'named without a tag, only the sender answered' => [$named,
                ['Answer whether the customer named this address as a wallet of their own that needs no destination tag.']],
            'named without a tag, confirmed' => [$named + ['own_wallet_named' => 'confirmed'], true],
            'named without a tag, blank tags' => [$named + ['destination_tag' => '  ', 'destination_tag_repeat' => ' ',
                'own_wallet_named' => 'confirmed'], true],
            'named without a tag, unknown' => [$named + ['own_wallet_named' => 'unknown'], false],
            'named with a tag in one field' => [$named + ['destination_tag_repeat' => '7', 'own_wallet_named' => 'confirmed'], false],
            'named without an address' => [['destination' => '  '] + $named + ['own_wallet_named' => 'confirmed'],
                ['Enter the address the customer named.']],
            'named, an address the record cannot hold' => [['destination' => 'r' . $fox] + $named + ['own_wallet_named' => 'confirmed'],
                ['The address has characters the refund record cannot hold.']],
            'named, tags the record cannot hold' => [$named + ['destination_tag' => $fox, 'destination_tag_repeat' => $fox],
                ['The destination tag has characters the refund record cannot hold.']],
            'no destination' => [['destination_mode' => ''], ['Choose where the refund is paid back to.']],
            'a destination not offered' => [['destination_mode' => 'Named'], ['Choose where the refund is paid back to.']],
            'a list for a destination' => [['destination_mode' => ['named']], ['Choose where the refund is paid back to.']],
        ];
        $base = $this->params;
        foreach ($cases as $case => [$posted, $expected]) {
            $this->params = array_merge($base, $posted);
            $this->asked = [];
            $this->messages = [];

            $this->controller(Preview::class)->execute();
            if (is_bool($expected)) {
                $this->assertSame([], $this->block->view()['problems'], $case);
                $this->assertSame($expected, $this->asked[0][1]->ownWalletConfirmed, $case);
                continue;
            }
            $this->assertSame($expected, array_map('strval', $this->block->view()['problems']), $case);
            $this->controller(Create::class)->execute();
            $this->assertSame(array_map(static fn (string $text): array => ['error', $text], $expected), $this->messages, $case);
            $this->assertSame([], $this->asked, $case);
        }
    }

    /**
     * A named destination is shown to compare as the core read it, the tag as the core read it, and
     * "Create" is offered only with that view: not where the core read the sender, nor where a
     * typed tag was read as none, nor where something stands in the way. Without it, what was typed
     * stays in view as typed.
     */
    public function testANamedDestinationIsCreatedOnlyAsItWasShownToCompare(): void
    {
        $this->params = array_merge($this->params, ['destination_mode' => 'named', 'destination' => self::NAMED,
            'destination_tag' => '0042', 'destination_tag_repeat' => '0042']);
        $stated = RefundDestination::ORIGIN_STATED;
        $cases = [
            'read as named' => [self::preview([new RefundNotice(RefundNotice::CHECK_TAG_IN_WALLET, false)], self::NAMED, 42, $stated, false), true],
            'read as the sender' => [self::preview([], self::$customer, null, RefundDestination::ORIGIN_SENDER, false), false],
            'read as the sender, with a tag' => [self::preview([], self::$customer, 42, RefundDestination::ORIGIN_SENDER, false), false],
            'a typed tag read as none' => [self::preview([], self::NAMED, null, $stated, false), false],
            'something in the way' => [self::preview([new RefundNotice(RefundNotice::DESTINATION_NOT_ACTIVATED, true)], self::NAMED, 42, $stated, false), false],
        ];
        foreach ($cases as $case => [$preview, $compare]) {
            $this->preview = $preview;
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertSame($compare, str_contains($html, 'data-ld-review-compare'), $case);
            $this->assertSame($compare, str_contains($html, 'data-ld-refund-create'), $case);
            $this->assertSame($compare ? 1 : 0, substr_count($html, 'data-ld-review-destination'), $case);
            $this->assertSame($compare ? 1 : 0, substr_count($html, 'data-ld-review-tag'), $case);
            $this->assertSame($compare ? [] : [self::NAMED, '0042', '0042'], $this->enteredShown($html), $case);
            if ($compare) {
                $this->assertStringContainsString('<code>42</code>', $html, 'the tag as the core read it');
                $this->assertStringContainsString('Compare with the customer&#039;s message', $html);
                $this->assertStringContainsString('Check both character by character before you create it.', $html);
                $this->assertSame(['check_tag_in_wallet'], $this->noticesShown($html));
            }
        }
    }

    /**
     * A typed tag the core could not read is a mistake to correct, with its reason, and not "no
     * tag": neither the question about a wallet without one nor its missing answer is listed. What
     * was typed stays in view.
     */
    public function testATagTheCoreCouldNotReadIsToBeCorrected(): void
    {
        $refunds = $this->theCore();
        $cases = [
            'repetition_differs' => ['42', '24', 'The two entries of the destination tag differ.'],
            'not_a_tag' => ['4x', '4x', 'The destination tag is not a whole number between 0 and 4294967295.'],
        ];
        foreach ($cases as $reason => [$tag, $repeat, $text]) {
            $this->params = array_merge($this->params, ['destination_mode' => 'named', 'destination' => self::NAMED,
                'destination_tag' => $tag, 'destination_tag_repeat' => $repeat]);
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertSame([RefundNotice::TAG_INVALID, RefundNotice::CONFIRMATION_REQUIRED], array_map(
                static fn (RefundNotice $notice): string => $notice->code,
                $this->block->view()['preview']->blockers()
            ), $reason);
            $this->assertSame(['tag_invalid'], $this->noticesShown($html), $reason);
            $this->assertStringContainsString($text, $html, $reason);
            $this->assertStringNotContainsString('data-ld-review-answer', $html, $reason);
            $this->assertStringNotContainsString('data-ld-review-tag', $html, $reason);
            $this->assertSame([self::NAMED, $tag, $repeat], $this->enteredShown($html), $reason);
            $this->assertStringNotContainsString('data-ld-way-out', $html, $reason);
            $this->assertStringNotContainsString('data-ld-refund-create', $html, $reason);
        }
        $this->assertSame([], $refunds->findBySource('testnet', self::HASH));
    }

    /**
     * Where asking the customer would mend a refusal, the review says what to ask for: an address
     * and a tag for the sender, with the way to the form for one; the tag for an address the
     * customer named, or another address where that is the account the payment came from. "No
     * refund is created now" only where the merchant said "I don't know" to the core's question.
     */
    public function testEachWayOutSaysWhatToAskTheCustomerFor(): void
    {
        $stated = RefundDestination::ORIGIN_STATED;
        $named = ['destination_mode' => 'named', 'destination' => self::$customer, 'own_wallet' => '',
            'own_wallet_named' => 'confirmed'];
        $shared = static fn (array $context): array => [new RefundNotice(RefundNotice::SENDER_MAY_BE_SHARED, true,
            ['sender' => self::$customer] + $context)];
        $unconfirmed = [new RefundNotice(RefundNotice::CONFIRMATION_REQUIRED, true)];
        $toSender = 'Ask the customer for an address and a destination tag to pay back to, and enter both as an '
            . 'address the customer named.';
        $cases = [
            'sender, shared' => [['own_wallet' => 'unknown'], self::preview($shared(['reason' => 'source_tag',
                'source_tag' => '9']), needsConfirmation: false, sourceTag: 9), $toSender, true],
            'sender, unknown' => [['own_wallet' => 'unknown'], self::preview($unconfirmed),
                'No refund is created now. ' . $toSender, true],
            'named sender, source tag' => [$named, self::preview($shared(['reason' => 'source_tag', 'source_tag' => '9']),
                self::$customer, null, $stated, false, 9), 'This address is the account the payment came from. Ask the '
                . 'customer for the destination tag that goes with it (9, the payment\'s source tag, may be it: ask, do '
                . 'not assume), or for another address.', false],
            'named sender, a tag required' => [$named, self::preview($shared(['reason' => 'requires_tag']), self::$customer,
                null, $stated, false), 'This address is the account the payment came from. Ask the customer for the '
                . 'destination tag that goes with it, or for another address.', false],
            'named, a tag required' => [['destination' => self::EXCHANGE] + $named, self::preview([new RefundNotice(
                RefundNotice::TAG_REQUIRED, true)], self::EXCHANGE, null, $stated, false),
                'Ask the customer for the destination tag of this address.', false],
            'named, unknown' => [['destination' => self::NAMED, 'own_wallet_named' => 'unknown'] + $named,
                self::preview($unconfirmed, self::NAMED, null, $stated),
                'No refund is created now. Ask the customer for the destination tag of this address.', false],
            'named, unknown, no address' => [['destination' => 'rNotAnAddress', 'own_wallet_named' => 'unknown'] + $named,
                new RefundPreview([new RefundNotice(RefundNotice::DESTINATION_INVALID, true)], LedgerAmount::native('1.25'),
                    '1.5', null, null, $stated, self::$merchant, false, null), null, false],
        ];
        $base = $this->params;
        foreach ($cases as $case => [$posted, $preview, $text, $toNamed]) {
            $this->params = array_merge($base, $posted);
            $this->preview = $preview;
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertSame($text, $this->wayOutText($html), $case);
            $this->assertSame($toNamed, str_contains($html, 'data-ld-refund-to-named'), $case);
            $this->assertStringNotContainsString('data-ld-refund-create', $html, $case);
        }

        // The way to an address the customer named: the form with that chosen, its fields empty, no answer given.
        $this->params = array_merge($base, ['own_wallet' => 'unknown']);
        $this->preview = $cases['sender, shared'][1];
        $this->controller(Preview::class)->execute();
        $this->params = $this->hiddenFields($this->render('review'), 'to-named');
        $this->assertSame(['form_key' => 'fk', 'order_id' => '42', 'source' => self::HASH]
            + array_merge(self::TYPED, ['destination_mode' => 'named', 'own_wallet' => '']), $this->params);
        $this->controller(NewAction::class)->execute();
        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $html = $this->render('form');

        $this->assertStringContainsString('name="destination_mode" value="named" checked>', $html);
        $this->assertSame(3, substr_count($html, ' checked>'), 'purpose, amount and the destination, no answer');
        foreach (['destination', 'destination_tag', 'destination_tag_repeat'] as $field) {
            $this->assertSame([''], $this->inputValues($html, $field), $field);
        }
    }

    /**
     * The source tag the payment carried is shown on the review as a hint, and no field holds it:
     * not on the review, not on the form the way out leads to
     */
    public function testASourceTagIsAHintAndNeverInAField(): void
    {
        $this->theCore([], 9);
        $this->params['own_wallet'] = 'unknown';

        $this->controller(Preview::class)->execute();
        $html = $this->render('review');

        $this->assertSame(['sender_may_be_shared'], $this->noticesShown($html));
        $this->assertStringContainsString('<code>9</code>', $html);
        $this->assertStringContainsString('(a hint only; it is not used as destination tag)', $html);
        $this->assertNotContains('9', $this->inputValues($html));

        $this->params = $this->hiddenFields($html, 'to-named');
        $this->controller(NewAction::class)->execute();
        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $form = $this->render('form');
        $this->assertNotContains('9', $this->inputValues($form));
        $this->assertStringNotContainsString('value="9"', $form);
    }

    /**
     * "Create" with a named destination the review would have refused, posted all the same, is
     * refused by the core, and no refund exists
     */
    public function testAForgedCreateWithANamedDestinationIsRefusedByTheCore(): void
    {
        $refunds = $this->theCore([self::EXCHANGE => 0x00020000]);
        $named = ['destination_mode' => 'named', 'destination' => self::NAMED];
        $cases = [
            'the tags differ' => [$named + ['destination_tag' => '7', 'destination_tag_repeat' => '8'],
                'The two entries of the destination tag differ.'],
            'the shop\'s own account' => [['destination' => self::$merchant, 'own_wallet_named' => 'confirmed'] + $named,
                'The destination is your own receiving account.'],
            'an account that requires a tag' => [['destination' => self::EXCHANGE, 'own_wallet_named' => 'confirmed'] + $named,
                'The destination account requires a destination tag.'],
            'the sender, which carried no tag, with no answer' => [['destination' => self::$customer,
                'own_wallet_named' => 'unknown'] + $named, 'Without a destination tag the refund needs your '
                . 'confirmation that the customer paid from a wallet of their own.'],
        ];
        $base = $this->params;
        foreach ($cases as $case => [$posted, $text]) {
            $this->params = array_merge($base, $posted);
            $this->messages = [];

            $this->controller(Preview::class)->execute();
            $this->assertStringNotContainsString('data-ld-refund-create', $this->render('review'), $case);
            $this->controller(Create::class)->execute();

            $this->assertContains(['error', $text], $this->messages, $case);
            $this->assertSame(['ledgerdirect/refund/new', ['order_id' => '42', 'source' => self::HASH]], $this->path, $case);
        }
        $this->assertSame([], $refunds->findBySource('testnet', self::HASH));
    }

    /**
     * A named destination is created as it was compared: with the tag typed twice, or without one
     * where the merchant vouched for that address; each is made known to whoever may edit orders
     */
    public function testANamedDestinationIsCreatedAndMadeKnown(): void
    {
        $told = [];
        $notifier = $this->createMock(RefundNotifier::class);
        $notifier->expects($this->exactly(2))->method('destinationEntered')->willReturnCallback(
            function (Refund $refund) use (&$told): void {
                $told[] = $refund;
            }
        );
        $refunds = $this->theCore([], null, $notifier);
        $cases = [
            'with a tag' => [['destination' => self::NAMED, 'destination_tag' => '7', 'destination_tag_repeat' => '7'],
                '<code>7</code>', null],
            'without a tag, vouched for' => [['destination' => self::EXCHANGE, 'own_wallet_named' => 'confirmed'],
                '<strong>none</strong>', RefundDestination::ATTESTATION_OWN_WALLET],
        ];
        $base = array_merge($this->params, ['destination_mode' => 'named', 'amount' => '0.1', 'own_wallet' => 'confirmed']);
        foreach ($cases as $case => [$posted, $tag, $attestation]) {
            $this->params = array_merge($base, $posted);
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertStringContainsString('data-ld-review-compare', $html, $case);
            $this->assertStringContainsString($tag, $html, $case);
            $this->assertSame($attestation !== null, str_contains(
                $html,
                'Yes, the customer said explicitly: their own wallet, no tag needed'
            ), $case);
            $this->params = $this->hiddenFields($html, 'create');
            $this->controller(Create::class)->execute();
            $this->assertSame('success', $this->messages[array_key_last($this->messages)][0], $case);
        }

        $created = $refunds->findBySource('testnet', self::HASH);
        $this->assertCount(2, $created);
        $this->assertSame([[self::NAMED, 7, null], [self::EXCHANGE, null, RefundDestination::ATTESTATION_OWN_WALLET]], array_map(
            static fn (Refund $refund): array => [$refund->destination->account, $refund->destination->tag,
                $refund->destination->attestation],
            $created
        ));
        $this->assertSame([RefundDestination::ORIGIN_STATED, RefundDestination::ORIGIN_STATED], array_map(
            static fn (Refund $refund): string => $refund->destination->origin,
            $told
        ));
        $this->assertSame(['clerk<a', 'clerk<a'], array_map(static fn (Refund $refund): string => $refund->createdBy, $told));
    }

    /**
     * A hostile address and tag are escaped wherever they show: in the compare view, as typed where
     * the core refuses them, in the fields the review carries on, and in the form "Change" leads
     * back to
     */
    public function testAHostileAddressAndTagAreEscaped(): void
    {
        $hostile = '"><script>alert(2)</script>';
        $this->params = array_merge($this->params, ['destination_mode' => 'named', 'destination' => $hostile,
            'destination_tag' => $hostile, 'destination_tag_repeat' => $hostile]);
        // No core reads such an address; this preview does, so that the compare view shows it.
        $this->preview = self::preview([], $hostile, 7, RefundDestination::ORIGIN_STATED, false);

        $this->controller(Preview::class)->execute();
        $html = $this->render('review');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(2)&lt;/script&gt;</code>', $html);
        $hidden = $this->hiddenFields($html, 'change');
        $this->assertSame([$hostile, $hostile, $hostile], [$hidden['destination'], $hidden['destination_tag'],
            $hidden['destination_tag_repeat']]);

        $this->preview = self::preview([new RefundNotice(RefundNotice::DESTINATION_INVALID, true)], null, null,
            RefundDestination::ORIGIN_STATED, false);
        $this->controller(Preview::class)->execute();
        $refused = $this->render('review');
        $this->assertStringNotContainsString('<script', $refused);
        $this->assertSame([$hostile, $hostile, $hostile], $this->enteredShown($refused));

        $this->params = $hidden;
        $this->controller(NewAction::class)->execute();
        $this->isPost = false;
        $this->controller(NewAction::class)->execute();
        $form = $this->render('form');
        $this->assertStringNotContainsString('<script', $form);
        foreach (['destination', 'destination_tag', 'destination_tag_repeat'] as $field) {
            $this->assertSame([$hostile], $this->inputValues($form, $field), $field);
        }
    }

    /**
     * The facade over the core with tables in memory and a node that knows the payment: the
     * accounts as their flags say, the payment with a source tag if it carried one
     *
     * @param array<string, int> $flags an account's flags; none for every other
     * @return InMemoryRefundRepository the refunds the core stores
     */
    private function theCore(array $flags = [], ?int $sourceTag = null, ?RefundNotifier $notifier = null): InMemoryRefundRepository
    {
        $refunds = new InMemoryRefundRepository();
        $payments = new InMemoryXrplTransactionRepository();
        $payment = ['hash' => self::HASH, 'TransactionType' => 'Payment', 'Account' => self::$customer,
            'Destination' => self::$merchant, 'DestinationTag' => 4711, 'Amount' => '1500000']
            + ($sourceTag === null ? [] : ['SourceTag' => $sourceTag]);
        $meta = ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '1500000'];
        $payments->saveTransactions([new XrplTransaction('testnet', '22475065', self::HASH, 'C0000FA000010001',
            self::$customer, self::$merchant, 4711, 848500511, $meta, $payment)]);
        $node = new class ($payment + ['meta' => $meta, 'validated' => true, 'ledger_index' => 22_475_065], $flags) extends StubHttpClient {
            public function __construct(private readonly array $payment, private readonly array $flags)
            {
                parent::__construct();
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $call = json_decode((string) $request->getBody(), true);
                $account = $call['params'][0]['account'] ?? '';
                $result = match ($call['method']) {
                    'tx' => $this->payment,
                    'account_info' => ['account_data' => ['Account' => $account, 'Balance' => '50000000',
                        'Flags' => $this->flags[$account] ?? 0, 'Sequence' => 7]],
                    default => ['transactions' => [], 'marker' => null,
                        'state' => ['validated_ledger' => ['seq' => 22_475_500]]],
                };

                return new Response(200, [], json_encode(['result' => $result + ['status' => 'success']]));
            }
        };
        $this->facade = new RefundFacade(
            $this->inMemoryRefundServices(['XRPL' => $refunds], ['XRPL' => $payments], null, $node),
            $this->orderPayments,
            $notifier ?? $this->createStub(RefundNotifier::class),
            new Explorer(),
            new NullLogger(),
            $this->createStub(RefundBooking::class),
            $this->createStub(LockManagerInterface::class)
        );

        return $refunds;
    }

    /**
     * The hidden fields of one of the review's forms, as a browser posts them
     *
     * @return array<string, string>
     */
    private function hiddenFields(string $html, string $form): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $fields = [];
        foreach ((new \DOMXPath($document))->query('//form[@data-ld-refund-' . $form . ']//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $fields;
    }

    /**
     * The values of the inputs named so, or of all of them
     *
     * @return list<string>
     */
    private function inputValues(string $html, ?string $name = null): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $values = [];
        $query = $name === null ? '//input' : '//input[@name="' . $name . '"]';
        foreach ((new \DOMXPath($document))->query($query) as $input) {
            $values[] = $input->getAttribute('value');
        }

        return $values;
    }

    /**
     * The values the review shows as typed, in their order
     *
     * @return list<string>
     */
    private function enteredShown(string $html): array
    {
        preg_match_all('~<tr data-ld-review-entered>\s*<th>[^<]*</th>\s*<td><code>([^<]*)</code>~', $html, $found);

        return array_map(static fn (string $value): string => html_entity_decode($value, ENT_QUOTES), $found[1]);
    }

    /**
     * The codes of the notices the review lists, in their order
     *
     * @return list<string>
     */
    private function noticesShown(string $html): array
    {
        preg_match_all('/data-ld-notice="([^"]+)"/', $html, $codes);

        return $codes[1];
    }

    /**
     * The sentence of the review's way out, without its button; null where there is none
     */
    private function wayOutText(string $html): ?string
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $box = (new \DOMXPath($document))->query('//div[@data-ld-way-out]')->item(0);
        if ($box === null) {
            return null;
        }
        $text = '';
        foreach ($box->childNodes as $node) {
            $text .= $node instanceof \DOMText ? $node->textContent : '';
        }

        return trim($text);
    }

    /**
     * The page's template as Magento's PHP engine renders it
     */
    private function render(string $template): string
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('processResponseBody')->willReturnArgument(0);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);
        $render = static function (PageBlock $block, Escaper $escaper, string $file): string {
            ob_start();
            include $file;

            return (string) ob_get_clean();
        };

        return $render($this->block, $escaper, dirname(__DIR__, 5) . '/view/adminhtml/templates/refund/' . $template . '.phtml');
    }

    private static function answer(array $limits): array
    {
        return ['chain' => 'XRPL', 'network' => 'testnet', 'quoteCurrency' => 'EUR', 'payments' => [[
            'hash' => self::HASH,
            'sender' => self::$customer,
            'amount' => ['value' => '1.5', 'asset' => 'XRP', 'issuer' => null],
            'quotedAsset' => true,
            'refunds' => ['refundable' => '1.5', 'limits' => $limits, 'requests' => []],
        ]]];
    }

    private static function preview(
        array $notices,
        ?string $destination = null,
        ?int $tag = null,
        string $origin = RefundDestination::ORIGIN_SENDER,
        bool $needsConfirmation = true,
        ?int $sourceTag = null
    ): RefundPreview {
        return new RefundPreview($notices, LedgerAmount::native('1.25'), '1.5', $destination ?? self::$customer, $tag,
            $origin, self::$merchant, $needsConfirmation, $sourceTag);
    }

    private function controller(string $class): RefundPageAction
    {
        $this->block = null;
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(fn (string $name) => $this->params[$name] ?? null);
        $request->method('getPostValue')->willReturnCallback(
            fn (?string $name = null) => !$this->isPost ? null : ($name === null ? $this->params : $this->params[$name] ?? null)
        );
        $request->method('isPost')->willReturnCallback(fn (): bool => $this->isPost);
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function (string $path, array $params = []) use ($redirect) {
            $this->path = [$path, $params];

            return $redirect;
        });
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnCallback(
            fn (string $name) => $name === RefundPageAction::BLOCK ? $this->block = $this->pageBlock() : false
        );
        $page = $this->createStub(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturnCallback(
            static fn (string $type) => $type === ResultFactory::TYPE_PAGE ? $page : $redirect
        );
        $messages = $this->createStub(ManagerInterface::class);
        foreach (['success', 'notice', 'warning', 'error'] as $type) {
            $messages->method('add' . ucfirst($type) . 'Message')->willReturnCallback(
                function ($text) use ($type, $messages) {
                    $this->messages[] = [$type, (string) $text];

                    return $messages;
                }
            );
        }
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => in_array($resource, $this->rights, true)
        );
        $user = $this->createStub(User::class);
        $user->method('getUserName')->willReturnCallback(fn (): string => $this->user);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getAuth')->willReturn($auth);

        $facade = $this->facade ?? $this->stubFacade();
        $input = new RefundInput($this->orderPayments, $facade);

        return new $class($context, $input, $facade, new RefundNoticeText(), $this->presenter(), new NullLogger(),
            new RefundForm($input), $this->draft);
    }

    /**
     * The facade with the payment of this test, recording what it is asked; the request is built
     * as the facade builds it
     */
    private function stubFacade(): RefundFacade
    {
        $real = (new \ReflectionClass(RefundFacade::class))->newInstanceWithoutConstructor();
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturn(true);
        $facade->method('payments')->willReturnCallback(fn (): array => $this->answer);
        $facade->method('request')->willReturnCallback(fn (...$arguments) => $real->request(...$arguments));
        $facade->method('preview')->willReturnCallback(function (RefundRequest $request): RefundPreview {
            $this->asked[] = ['preview', $request];

            return $this->preview;
        });
        $facade->method('create')->willReturnCallback(function (RefundRequest $request) {
            $this->asked[] = ['create', $request];

            return $this->created instanceof \Throwable ? throw $this->created : $this->created;
        });

        return $facade;
    }

    private function pageBlock(): PageBlock
    {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(static fn (string $route): string => 'https://shop.test/admin/' . $route . '/key/k/');
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('fk');

        return new PageBlock($this->createStub(BlockContext::class), $url, $formKey, new RefundNoticeText(), $this->presenter(),
            new RefundForm(new RefundInput($this->orderPayments, $this->createStub(RefundFacade::class))));
    }

    private function presenter(): Presenter
    {
        return new Presenter(new QrCode(), $this->createStub(TimezoneInterface::class));
    }
}
