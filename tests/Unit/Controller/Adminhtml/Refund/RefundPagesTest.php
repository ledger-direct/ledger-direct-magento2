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

    private const TYPED = [
        'purpose' => 'order_refund',
        'amount_mode' => 'asset',
        'amount' => '1.25',
        'fiat_amount' => '',
        'reason' => '"><script>alert(1)</script>',
        'own_wallet' => 'confirmed',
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
     * The review asks the core with the fields of this release only, renders exactly the checked
     * values into "Create", and "Create" asks the core for the very same request
     */
    public function testTheReviewCarriesExactlyTheCheckedValuesToCreate(): void
    {
        // A destination is no field of this release; an amount of the way not chosen is no value.
        $this->params += ['destination' => 'rPT1Sjq2YGrBMTttX4GZHjKu9dyfzbpAYe', 'destinationTag' => '7',
            'destinationTagRepeat' => '7', 'destination_tag' => '7'];
        $this->params['fiat_amount'] = '9';

        $this->controller(Preview::class)->execute();
        [$what, $checked] = $this->asked[0];

        $this->assertSame('preview', $what);
        $this->assertSame(
            [null, null, null, '1.25', null, false, true, self::TYPED['reason'], 'clerk<a', self::HASH, '42', '12.5'],
            [$checked->destination, $checked->destinationTag, $checked->destinationTagRepeat, $checked->amount,
                $checked->fiatAmount, $checked->everything, $checked->ownWalletConfirmed, $checked->reason,
                $checked->createdBy, $checked->sourceHash, $checked->platformReference, $checked->orderValue]
        );

        $this->params = $this->hiddenFields($this->render('review'), 'create');
        $this->assertSame(['form_key' => 'fk', 'order_id' => '42', 'source' => self::HASH] + self::TYPED, $this->params);

        $this->controller(Create::class)->execute();

        $this->assertSame('create', $this->asked[1][0]);
        $this->assertEquals($checked, $this->asked[1][1]);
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
     * What stands in the way is an error with what to do instead, and there is no "Create"
     */
    public function testARefusedPreviewOffersNoCreateAndSaysWhatToDo(): void
    {
        $cases = [
            'shared' => [new RefundNotice(RefundNotice::SENDER_MAY_BE_SHARED, true, ['reason' => 'source_tag', 'source_tag' => 9])],
            'not confirmed' => [new RefundNotice(RefundNotice::CONFIRMATION_REQUIRED, true)],
        ];
        $this->params['own_wallet'] = 'unknown';
        foreach ($cases as $case => $notices) {
            $this->preview = self::preview($notices);
            $this->controller(Preview::class)->execute();
            $html = $this->render('review');

            $this->assertStringContainsString('class="message message-error"', $html, $case);
            $this->assertStringContainsString('data-ld-way-out>', $html, $case);
            $this->assertStringContainsString('data-ld-refund-change', $html, $case);
            $this->assertStringNotContainsString('data-ld-refund-create', $html, $case);
        }
        $this->assertStringContainsString('No refund is created now', $html);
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
        $this->assertSame(3, substr_count($html, ' checked'));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;</textarea>', $html);
    }

    /**
     * "Create" is no promise of the review: a request the review would have refused, posted all the
     * same, is refused by the core and no refund exists; answered, the same form creates one
     */
    public function testACreateTheReviewWouldHaveRefusedIsRefusedByTheCore(): void
    {
        $refunds = new InMemoryRefundRepository();
        $payments = new InMemoryXrplTransactionRepository();
        $payment = ['hash' => self::HASH, 'TransactionType' => 'Payment', 'Account' => self::$customer,
            'Destination' => self::$merchant, 'DestinationTag' => 4711, 'Amount' => '1500000'];
        $meta = ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '1500000'];
        $payments->saveTransactions([new XrplTransaction('testnet', '22475065', self::HASH, 'C0000FA000010001',
            self::$customer, self::$merchant, 4711, 848500511, $meta, $payment)]);
        // A node that knows the payment, and two accounts that ask for no tag
        $node = new class ($payment + ['meta' => $meta, 'validated' => true, 'ledger_index' => 22_475_065]) extends StubHttpClient {
            public function __construct(private readonly array $payment)
            {
                parent::__construct();
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $call = json_decode((string) $request->getBody(), true);
                $result = match ($call['method']) {
                    'tx' => $this->payment,
                    'account_info' => ['account_data' => ['Account' => $call['params'][0]['account'],
                        'Balance' => '50000000', 'Flags' => 0, 'Sequence' => 7]],
                    default => ['transactions' => [], 'marker' => null,
                        'state' => ['validated_ledger' => ['seq' => 22_475_500]]],
                };

                return new Response(200, [], json_encode(['result' => $result + ['status' => 'success']]));
            }
        };
        $this->facade = new RefundFacade(
            $this->inMemoryRefundServices(['XRPL' => $refunds], ['XRPL' => $payments], null, $node),
            $this->orderPayments,
            $this->createStub(RefundNotifier::class),
            new Explorer(),
            new NullLogger(),
            $this->createStub(RefundBooking::class),
            $this->createStub(LockManagerInterface::class)
        );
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

    private static function preview(array $notices): RefundPreview
    {
        return new RefundPreview($notices, LedgerAmount::native('1.25'), '1.5', self::$customer, null,
            RefundDestination::ORIGIN_SENDER, self::$merchant, true, null);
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

        return new PageBlock($this->createStub(BlockContext::class), $url, $formKey, new RefundNoticeText(), $this->presenter());
    }

    private function presenter(): Presenter
    {
        return new Presenter(new QrCode(), $this->createStub(TimezoneInterface::class));
    }
}
