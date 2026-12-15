<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Block\Adminhtml\Order\View\Tab;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\PaymentMethods;
use Hardcastle\LedgerDirect\Model\QrCode;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use Hardcastle\LedgerDirect\ViewModel\ReceivedPayments as Presenter;
use InvalidArgumentException;
use Magento\Backend\Block\Widget\Tab\TabInterface;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\ZendEscaper;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Block\Adminhtml\Order\View\Tabs as OrderViewTabs;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The order view's tab "LedgerDirect": for whom it shows, that opening it asks no node, and what
 * it renders, escaped, from the order's received payments and refunds
 */
class ReceivedPaymentsTest extends TestCase
{
    use Refunds;

    private const MODULE = __DIR__ . '/../../../../../../..';

    private const TEMPLATE = self::MODULE . '/view/adminhtml/templates/order/view/tab/received-payments.phtml';

    private const TAG = 31337;

    private const OPENER = 'Hardcastle_LedgerDirect/js/order/view/tab/open';

    /** @var string[] */
    private array $rights = [ReceivedPayments::RESOURCE];

    /** @var mixed the request's `active_tab` */
    private $activeTab = null;

    /** Where the block sits: in the order view's tabs, under another block, or in no layout */
    private string $parent = 'tabs';

    private ?string $tabsId = null;

    private string $method = 'xrp_payment';

    /** @var PaymentIntent|InvalidArgumentException|null */
    private $intent;

    private XrplTransactionRepositoryInterface $payments;

    private RefundRepositoryInterface $refunds;

    private StubHttpClient $http;

    /** @var array<int, array<int, mixed>> every sync asked of the order payment service */
    private array $syncs = [];

    protected function setUp(): void
    {
        $this->intent = self::intent();
        $this->payments = new InMemoryXrplTransactionRepository();
        $this->refunds = new InMemoryRefundRepository('XRPL');
        $this->http = new StubHttpClient();
    }

    public function testTheLayoutAddsItAsATabOfTheOrderView(): void
    {
        $layout = simplexml_load_file(self::MODULE . '/view/adminhtml/layout/sales_order_view.xml');
        $this->assertNotFalse($layout);

        $block = $layout->xpath('//referenceBlock[@name="sales_order_tabs"]/block')[0];
        $tab = $layout->xpath('//referenceBlock[@name="sales_order_tabs"]/action[@method="addTab"]/argument');

        $this->assertSame(ReceivedPayments::class, (string) $block['class']);
        $this->assertSame([ReceivedPayments::TAB, (string) $block['name']], array_map('strval', $tab));
        $this->assertInstanceOf(TabInterface::class, $this->block());
    }

    /**
     * One of the module's methods and the right to view orders; the order's state does not matter
     */
    public function testTheTabShowsForTheModulesOrdersToWhoeverMayViewOrders(): void
    {
        foreach ((new PaymentMethods())->codes() as $method) {
            $this->method = $method;
            foreach ([Order::STATE_PROCESSING, Order::STATE_CANCELED, Order::STATE_CLOSED] as $state) {
                $this->assertTrue($this->block('42', $state)->canShowTab(), $method . ' ' . $state);
            }
        }

        $this->method = 'checkmo';
        $this->assertFalse($this->block()->canShowTab());

        $this->method = 'xrp_payment';
        $this->rights = ['Magento_Sales::actions_edit', 'Magento_Sales::sales_order'];
        $this->assertFalse($this->block()->canShowTab());

        $this->rights = [ReceivedPayments::RESOURCE];
        $this->assertFalse($this->block('0')->canShowTab());
        $this->assertFalse($this->block('missing')->canShowTab());
        $this->assertFalse($this->block(null)->canShowTab());
    }

    /**
     * Opening the order reads the local tables and asks no node, also with an open refund on it
     * (LD-0054); "Refresh" is a form that posts, nothing that runs by itself
     */
    public function testOpeningTheTabNeverAsksTheLedger(): void
    {
        $this->paid('A', '1500000');
        $this->refunds->insert(self::aRefund(1, tag: 7));

        $html = $this->render($this->block());

        $this->assertSame([], $this->http->requestedUris);
        $this->assertSame([], $this->syncs);
        $this->assertStringContainsString('data-ld-refund="' . self::aRefund(1)->id . '"', $html);
        $this->assertMatchesRegularExpression(
            '#<form class="actions" method="post" action="https://shop\.test/admin/ledgerdirect/payments/refresh/order_id/42/key/k/" data-ld-refresh>\s*<input type="hidden" name="form_key" value="fk">#',
            $html
        );
        $this->assertStringNotContainsString('<script', $html);
    }

    /**
     * The request to sign, its link and the codes of destination and tag only for an open refund
     */
    public function testTheLinkAndTheCodesOnlyForAnOpenRefund(): void
    {
        $this->paid('A', '3000000');
        $open = self::aRefund(1, tag: 7);
        $this->refunds->insert($open);
        $this->refunds->insert(self::aRefund(2, tag: 8)->cancelled(1_800_000_100));

        $html = $this->render($this->block());
        [$first, $second] = array_slice(explode('<article ', $html), 1);

        $this->assertStringContainsString('data-ld-refund-status="awaiting_execution"', $first);
        $this->assertStringContainsString('data-ld-payment-uri="', $first);
        $this->assertStringContainsString('data-ld-field="link"', $first);
        $this->assertSame(3, substr_count($first, '<img src="data&#x3A;image'));
        $this->assertStringContainsString('data-ld-refund-status="cancelled"', $second);
        $this->assertStringNotContainsString('data-ld-payment-uri', $second);
        $this->assertStringNotContainsString('data-ld-field="link"', $second);
        $this->assertStringNotContainsString('<img', $second);
    }

    /**
     * Each tile offers what its refund allows, to whoever may do it: "Look for the payment" while it
     * awaits its payment, and for whoever may edit orders "Withdraw" then too and "Name the
     * transaction" until it is paid. Each form posts the refund's id with the form key. "Refund"
     * opens the page for a new one, for whoever may edit orders.
     */
    public function testTheTileOffersWhatTheRefundAllowsToWhoeverMayDoIt(): void
    {
        $this->paid('A', '4500000');
        $this->refunds->insert(self::aRefund(1, tag: 7));
        $this->refunds->insert(self::aRefund(2, tag: 8)->cancelled(1_800_000_100));
        $this->refunds->insert(self::aRefund(3, tag: 9)->executed(str_repeat('C', 64), 22_475_200, 1_800_000_300,
            self::$merchant, LedgerAmount::native('1.5'), Refund::MATCHED_BY_REFERENCE, 1_800_000_300));
        $forms = fn (): array => array_map(
            static fn (string $tile): array => preg_match_all('/data-ld-refund-(look|cancel|attach)>/', $tile, $found)
                ? $found[1] : [],
            array_slice(explode('<article ', $this->render($this->block())), 1)
        );

        $this->rights = [ReceivedPayments::RESOURCE, ReceivedPayments::EDIT_RESOURCE];
        $this->assertSame([['look', 'cancel', 'attach'], ['attach'], []], $forms());
        $this->assertMatchesRegularExpression(
            '#<form method="post" action="https://shop\.test/admin/ledgerdirect/refund/cancel/order_id//key/k/" '
            . 'data-ld-refund-cancel>\s*<input type="hidden" name="form_key" value="fk"><input type="hidden" '
            . 'name="refund_id" value="' . self::aRefund(1)->id . '">#',
            $this->render($this->block())
        );

        $this->assertSame(1, substr_count($this->render($this->block()), 'data-ld-refund-new>'));

        $this->rights = [ReceivedPayments::RESOURCE];
        $this->assertSame([['look'], [], []], $forms());
        $this->assertStringNotContainsString('data-ld-refund-new', $this->render($this->block()));

        // Nothing left to pay back: no "Refund", also for whoever may edit orders.
        $this->rights = [ReceivedPayments::RESOURCE, ReceivedPayments::EDIT_RESOURCE];
        $this->refunds->insert(self::aRefund(4, tag: 10));
        $this->assertStringContainsString('Nothing can be paid back from this payment now.', $this->render($this->block()));
        $this->assertStringNotContainsString('data-ld-refund-new', $this->render($this->block()));
    }

    /**
     * Who entered a destination, that it is not the sender's account, and who vouched for it without
     * a tag: each line with its own attribute, none for the sender's own account with its tag
     */
    public function testTheDestinationLinesCarryTheirOwnAttributes(): void
    {
        $entered = self::aRefund(1, origin: RefundDestination::ORIGIN_STATED)->toArray();
        $entered['destination']['account'] = 'rPT1Sjq2YGrBMTttX4GZHjKu9dyfzbpAYe';
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturn(true);
        $facade->method('payments')->willReturn([
            'chain' => 'XRPL', 'network' => 'testnet', 'explorerBase' => '', 'refundsUnreadable' => false,
            'payments' => [[
                'hash' => str_repeat('A', 64), 'sender' => self::$customer, 'date' => '2026-11-20T10:00:00+00:00',
                'amount' => ['value' => '1.5', 'asset' => 'XRP', 'issuer' => null], 'quotedAsset' => false,
                'refunds' => [
                    'refunded' => '0', 'pending' => '1.5', 'refundable' => '0', 'limits' => [],
                    'requests' => [
                        ['refund' => $entered, 'paymentUri' => null],
                        ['refund' => self::aRefund(2, tag: 7)->toArray(), 'paymentUri' => null],
                    ],
                ],
            ]],
        ]);

        $html = $this->render($this->block('42', Order::STATE_PROCESSING, $facade));
        [$first, $second] = array_slice(explode('<article ', $html), 1);

        foreach (['data-ld-refund-entered', 'data-ld-refund-not-sender', 'data-ld-refund-vouched'] as $attribute) {
            $this->assertSame(1, substr_count($first, $attribute), $attribute);
            $this->assertStringNotContainsString($attribute, $second, $attribute);
        }
    }

    public function testAnUnreadableRefundTableIsNamedAndThePaymentsStay(): void
    {
        $this->paid('A', '1500000');
        $broken = $this->createStub(RefundRepositoryInterface::class);
        $broken->method('findBySource')->willThrowException(new RuntimeException('Base table or view not found'));
        $this->refunds = $broken;

        $html = $this->render($this->block());

        $this->assertStringContainsString('data-ld-refunds-unreadable', $html);
        $this->assertStringContainsString('The refunds of this order could not be read.', $html);
        $this->assertStringContainsString('data-ld-payment="' . str_repeat('A', 64) . '"', $html);
        $this->assertStringNotContainsString('Can still go back', $html);
    }

    /**
     * A record that is not there or cannot be read, and a list that cannot be loaded, are said in
     * the tab; none of them throws into the order view, and none offers "Refresh"
     */
    public function testWhatCannotBeReadIsNamedNotThrown(): void
    {
        $cases = [
            'This order has no LedgerDirect payment record yet.' => null,
            'The payment record of this order cannot be read.' => new InvalidArgumentException('Missing schema_version'),
        ];
        foreach ($cases as $text => $intent) {
            $this->intent = $intent;
            $html = $this->render($this->block());
            $this->assertStringContainsString($text, $html);
            $this->assertStringNotContainsString('data-ld-refresh', $html);
        }

        $this->intent = self::intent();
        $broken = $this->createStub(XrplTransactionRepositoryInterface::class);
        $broken->method('findTransactions')->willThrowException(new RuntimeException('gone'));
        $this->payments = $broken;
        $html = $this->render($this->block());
        $this->assertStringContainsString('The received payments could not be loaded.', $html);
        $this->assertStringNotContainsString('data-ld-refresh', $html);
    }

    /**
     * Every value from the record reaches the page as text: a user name like "clerk<a", a reason,
     * a note, an address; and a link only where the explorer's base is the start of it
     */
    public function testEveryValueFromTheRecordIsEscaped(): void
    {
        $evil = '"><img src=x onerror=alert(1)>clerk<a';
        $open = self::aRefund(1, origin: RefundDestination::ORIGIN_STATED, createdBy: $evil)->toArray();
        $open['id'] = $evil;
        $open['reason'] = $evil;
        $open['fiat_amount'] = $evil;
        $open['network'] = $evil;
        $open['destination']['account'] = $evil;
        $open['asset'] = ['native' => false, 'currency' => $evil, 'issuer' => $evil];
        $open['amount'] = $evil;
        $open['findings'] = [
            ['code' => 'tag_mismatch', 'hash' => $evil, 'account' => $evil, 'result' => $evil],
            ['code' => 'payment_after_refund', 'hash' => $evil, 'account' => $evil, 'result' => $evil],
        ];
        $paid = $open;
        $paid['status'] = Refund::STATUS_EXECUTED;
        $paid['destination']['tag'] = $evil;
        $paid['execution'] = [
            'hash' => $evil, 'ledger_index' => 1, 'executed_at' => 1, 'account' => $evil,
            'delivered_amount' => $evil, 'matched_by' => 'key', 'deviations' => [$evil],
        ];
        $paid['booking'] = ['claimed_until' => null, 'booked_at' => 2, 'note' => $evil];
        $unknown = $open;
        $unknown['status'] = $evil;
        $unknown['purpose'] = $evil;
        $unknown['findings'] = [['code' => $evil, 'hash' => $evil, 'account' => $evil, 'result' => $evil]];
        $answer = [
            'chain' => $evil,
            'network' => $evil,
            'explorerBase' => 'javascript:alert(1)//',
            'refundsUnreadable' => false,
            'payments' => [[
                'id' => $evil, 'hash' => $evil, 'sender' => $evil, 'date' => '2026-11-20T10:00:00+00:00',
                'amount' => ['value' => $evil, 'asset' => $evil, 'issuer' => $evil],
                'quotedAsset' => false, 'explorerUrl' => 'javascript:alert(1)',
                'refunds' => [
                    'refunded' => $evil, 'pending' => $evil, 'refundable' => $evil,
                    'limits' => ['order_refund' => $evil],
                    'requests' => [
                        ['refund' => $open, 'paymentUri' => $evil],
                        ['refund' => $paid, 'paymentUri' => null],
                        ['refund' => $unknown, 'paymentUri' => null],
                    ],
                ],
            ]],
        ];
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturn(true);
        $facade->method('payments')->willReturn($answer);

        $html = $this->render($this->block('42', Order::STATE_PROCESSING, $facade));

        $this->assertStringContainsString('clerk&lt;a', $html);
        $this->assertStringContainsString('data-ld-payment-uri="', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('clerk<a', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertGreaterThan(40, substr_count($html, 'clerk&lt;a') + substr_count($html, 'clerk&#x3C;a'));
    }

    /**
     * "Refresh" leads back with `active_tab` naming this tab, also when it could not read the record:
     * the tab starts the script that opens it, with the ids of the order view's tabs and of this
     * tab's link, escaped
     */
    public function testTheTabStartsItsOpenerWhenTheRequestAsksForIt(): void
    {
        $this->activeTab = ReceivedPayments::TAB;
        $this->paid('A', '1500000');

        foreach ([self::intent(), null] as $intent) {
            $this->intent = $intent;
            $this->assertSame([
                'tabs' => 'sales_order_view_tabs',
                'link' => 'sales_order_view_tabs_ledger_direct_payments',
            ], $this->opener($this->render($this->block())));
        }

        $this->tabsId = 'tabs"</script><script>alert(1)</script>';
        $html = $this->render($this->block());
        $this->assertSame(
            ['tabs' => $this->tabsId, 'link' => $this->tabsId . '_' . ReceivedPayments::TAB],
            $this->opener($html)
        );
        $this->assertStringNotContainsString('<script>alert', $html);

        $this->assertFileExists(self::MODULE . '/view/adminhtml/web/js/order/view/tab/open.js');
    }

    /**
     * Opening the order, a request for another tab, and a block outside the order view's tabs start
     * no script, and none of them throws
     */
    public function testNoOpenerUnlessTheRequestAsksForThisTab(): void
    {
        foreach ([null, '', 'order_info', ReceivedPayments::TAB . '_', [ReceivedPayments::TAB]] as $activeTab) {
            $this->activeTab = $activeTab;
            $case = var_export($activeTab, true);
            $this->assertNull($this->block()->activation(), $case);
            $this->assertStringNotContainsString('<script', $this->render($this->block()), $case);
        }

        $this->activeTab = ReceivedPayments::TAB;
        foreach (['other', 'none'] as $parent) {
            $this->parent = $parent;
            $this->assertNull($this->block()->activation(), $parent);
            $this->assertStringNotContainsString('<script', $this->render($this->block()), $parent);
        }
    }

    /**
     * The one init script the page carries, as RequireJS reads it: the opener's config
     *
     * @return array<string, mixed>
     */
    private function opener(string $html): array
    {
        $this->assertSame(1, substr_count($html, '<script'));
        $this->assertSame(1, preg_match('#<script type="text/x-magento-init">(.*?)</script>#s', $html, $init));
        $components = json_decode($init[1], true, 512, JSON_THROW_ON_ERROR)['*'];
        $this->assertSame([self::OPENER], array_keys($components));

        return $components[self::OPENER];
    }

    /**
     * The block as Magento's tabs widget builds it, on an order with id 42
     */
    private function block(
        ?string $orderId = '42',
        string $state = Order::STATE_PROCESSING,
        ?RefundFacade $facade = null
    ): ReceivedPayments {
        $activeTab = $this->activeTab;
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name) => match ($name) {
                'order_id' => $orderId,
                'active_tab' => $activeTab,
                default => null,
            }
        );
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        if ($this->parent !== 'none') {
            $layout = $this->createStub(LayoutInterface::class);
            $layout->method('getParentName')->willReturn('sales_order_tabs');
            $layout->method('getBlock')->willReturn(
                $this->parent === 'tabs' ? $this->orderViewTabs() : $this->createStub(Template::class)
            );
            $context->method('getLayout')->willReturn($layout);
        }

        $payment = $this->createStub(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn($this->method);
        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getState')->willReturn($state);
        $order->method('getPayment')->willReturn($payment);

        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('getOrderById')->willReturnCallback(
            static fn (int $id): OrderInterface => $id === 42
                ? $order
                : throw new \Magento\Framework\Exception\NoSuchEntityException(__('no such order'))
        );
        $orderPayments->method('readPaymentIntent')->willReturnCallback(
            fn (): ?PaymentIntent => $this->intent instanceof InvalidArgumentException ? throw $this->intent : $this->intent
        );
        $orderPayments->method('syncAccount')->willReturnCallback(function (...$arguments): string {
            $this->syncs[] = $arguments;

            return OrderPaymentService::SYNC_DONE;
        });

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => in_array($resource, $this->rights, true)
        );
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn (string $route, array $params = []): string => 'https://shop.test/admin/' . $route
                . '/order_id/' . ($params['order_id'] ?? '') . '/key/k/'
        );
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('fk');
        $dates = $this->createStub(TimezoneInterface::class);
        $dates->method('formatDateTime')->willReturn('20 Nov 2026, 10:00');

        $block = new ReceivedPayments(
            $context,
            $authorization,
            $orderPayments,
            new PaymentMethods(),
            $facade ?? $this->facade($orderPayments),
            new Presenter(new QrCode(), $dates),
            $url,
            $formKey,
            new NullLogger()
        );
        $block->setTabId(ReceivedPayments::TAB); // as the layout's addTab sets it

        return $block;
    }

    /**
     * Magento's tabs of the order view, with the id its own _construct() gives them
     */
    private function orderViewTabs(): OrderViewTabs
    {
        $tabs = (new \ReflectionClass(OrderViewTabs::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(OrderViewTabs::class, '_construct'))->invoke($tabs);
        if ($this->tabsId !== null) {
            $tabs->setId($this->tabsId);
        }

        return $tabs;
    }

    /**
     * The facade against the core's own refund services, with tables in memory and a node that
     * records every request
     */
    private function facade(OrderPaymentService $orderPayments): RefundFacade
    {
        $cache = new InMemoryCache();
        $factory = new HttpFactory();
        $logger = new NullLogger();
        $clients = $reconcilers = $throttles = $payments = $refunds = [];
        foreach (['XRPL', 'XAHAU'] as $chain) {
            $clients[$chain] = new XrplClient($this->http, $factory, $factory, $chain);
            $payments[$chain] = $chain === 'XRPL' ? $this->payments : new InMemoryXrplTransactionRepository();
            $refunds[$chain] = $chain === 'XRPL' ? $this->refunds : new InMemoryRefundRepository($chain);
            $reconcilers[$chain] = new RefundReconciler($clients[$chain], $refunds[$chain], $logger, null, $cache, $chain);
            $throttles[$chain] = new SyncThrottle($cache, $logger, chain: $chain, purpose: 'refund');
        }
        $services = new RefundServices(
            new ChainServices($clients, [], [], []),
            $this->createStub(DeploymentConfig::class),
            $logger,
            $payments,
            $refunds,
            $reconcilers,
            $throttles
        );

        return new RefundFacade($services, $orderPayments, $this->createStub(RefundNotifier::class), new Explorer(), $logger,
            $this->createStub(RefundBooking::class),
            $this->createStub(LockManagerInterface::class)
        );
    }

    /**
     * The template as Magento's PHP engine renders it: the block as $block, the escaper as $escaper
     */
    private function render(ReceivedPayments $block): string
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        $inline->method('processResponseBody')->willReturnArgument(0);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);

        $render = static function (ReceivedPayments $block, Escaper $escaper): string {
            ob_start();
            include self::TEMPLATE;

            return (string) ob_get_clean();
        };

        return $render($block, $escaper);
    }

    /**
     * A payment of the customer to the merchant's tag, stored as the sync stores one
     */
    private function paid(string $digit, string $drops): void
    {
        $this->payments->saveTransactions([new XrplTransaction(
            network: 'testnet',
            ledgerIndex: (string) (22_475_000 + ord($digit)),
            hash: str_repeat($digit, 64),
            ctid: 'C0000FA000010001',
            account: self::$customer,
            destination: self::$merchant,
            destinationTag: self::TAG,
            date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $drops],
            tx: ['TransactionType' => 'Payment', 'Account' => self::$customer, 'Destination' => self::$merchant],
        )]);
    }

    private static function intent(): PaymentIntent
    {
        return PaymentIntent::fromArray([
            'schema_version' => 1,
            'type' => 'xrp-payment',
            'chain' => 'XRPL',
            'network' => 'testnet',
            'base_asset' => 'XRP',
            'quote_currency' => 'EUR',
            'pairing' => 'XRP/EUR',
            'exchange_rate' => 8.3333,
            'amount_requested' => 1.5,
            'destination_account' => self::$merchant,
            'destination_tag' => self::TAG,
        ]);
    }
}
