<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\ViewModel;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Hardcastle\LedgerDirect\Api\Data\XrpPaymentInterface;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Helper\SystemConfig;
use Hardcastle\LedgerDirect\ViewModel\PaymentPage;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\Template;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\QrCode;

/**
 * What the template gets to see, per payment state: the numbers a customer types into a
 * wallet come out exactly as the core states them, and the payment request behind the QR
 * code follows the amount to send.
 */
class PaymentPageTest extends TestCase
{
    private const ACCOUNT = 'raXkRCAYkqaoFYCeVej93SzCTtiAbbRzAg';
    private const NOW = 1_700_000_000;
    private const TEMPLATE = __DIR__ . '/../../../view/frontend/templates/payment/index.phtml';
    private const SCRIPT = __DIR__ . '/../../../view/frontend/web/js/ledger-direct-payment-ui/payment-page.min.js';

    /** @var SystemConfig|MockObject */
    private $config;

    /** @var ScopeConfigInterface|MockObject */
    private $scopeConfig;

    /** @var StoreInterface|MockObject */
    private $store;

    private PaymentPage $viewModel;

    protected function setUp(): void
    {
        $this->config = $this->createMock(SystemConfig::class);
        $this->config->method('getQuoteExpirySeconds')->willReturn(300);
        $this->config->method('getPaymentPageLogoMode')->willReturn('shop');
        $this->config->method('getPaymentPageLogoFile')->willReturn('');
        $this->config->method('getPaymentPageAccentColor')->willReturn('#1f5eff');
        $this->config->method('getXamanApiKey')->willReturn('');
        $this->config->method('getWalletConnectProjectId')->willReturn('');

        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturn('');

        $priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $priceCurrency->method('format')->willReturnCallback(fn ($amount) => number_format((float) $amount, 2) . ' €');

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(fn ($path) => 'https://shop.test/' . $path);
        $urlBuilder->method('getBaseUrl')->willReturn('https://shop.test/media/');

        $assets = $this->createMock(Repository::class);
        $assets->method('getUrl')->willReturnCallback(fn ($id) => 'https://shop.test/static/' . str_replace('::', '/', $id));

        $this->store = $this->createMock(StoreInterface::class);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->store);

        $this->viewModel = new PaymentPage($this->config, $this->scopeConfig, $priceCurrency, $urlBuilder, $assets, $storeManager, new Explorer(), new QrCode());
    }

    public function testAWaitingXrpOrderShowsTheRequestInDropsAndInTheQrRequest(): void
    {
        $intent = $this->xrpIntent(0.83211, self::NOW + 200);
        $view = $this->viewModel->forBlock($this->block($intent, ['amount_requested' => '0.83211']));

        self::assertSame('waiting', $view['state']);
        self::assertSame(200, $view['seconds_left']);
        self::assertSame('3:20', $view['countdown']);
        self::assertSame('0.83211', $view['amount']);
        self::assertSame('0.83211', $view['amount_due']);
        self::assertSame('832110', $view['amount_drops']);
        self::assertNull($view['currency']);
        self::assertSame('https://xrplf.org//send?to=' . self::ACCOUNT . '&dt=123456&amount=0.83211&network=TESTNET', $view['payment_uri']);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $view['qr_data_uri']);
        self::assertSame('XRP', $view['asset']);
        self::assertSame('https://testnet.xrpl.org/transactions/', $view['explorer_base']);
        self::assertSame('XRPL', $view['chain']);
        self::assertSame(0, $view['paid_share']);
        self::assertSame('#1f5eff', $view['accent']);
    }

    /**
     * The code the page draws without JavaScript is the one it drew before the admin shared the
     * building block: the payment request, 320 pixels, a quiet zone of one module, as SVG
     */
    public function testTheQrCodeIsThePaymentRequestAsThePageAlwaysDrewIt(): void
    {
        $intent = $this->xrpIntent(0.83211, self::NOW + 200);
        $view = $this->viewModel->forBlock($this->block($intent, ['amount_requested' => '0.83211']));
        $writer = new Writer(new ImageRenderer(new RendererStyle(320, 1), new SvgImageBackEnd()));

        self::assertSame(
            'data:image/svg+xml;base64,' . base64_encode($writer->writeString($view['payment_uri'])),
            $view['qr_data_uri']
        );
    }

    public function testAPartialPaymentAsksForTheShortfall(): void
    {
        $intent = $this->xrpIntent(15.06378, self::NOW + 200)->withFulfillment('AA', 5.0, 'C1');
        $view = $this->viewModel->forBlock($this->block($intent, [
            'amount_requested' => '15.06378', 'amount_paid' => '5', 'amount_outstanding' => '10.06378',
        ]));

        self::assertSame('partial', $view['state']);
        self::assertSame('10.06378', $view['amount_due']);
        self::assertSame('10063780', $view['amount_drops']);
        self::assertStringContainsString('&amount=10.06378', $view['payment_uri']);
        self::assertSame(33, $view['paid_share']);
    }

    public function testATokenOrderCarriesCurrencyAndIssuer(): void
    {
        $intent = PaymentIntent::quote(
            type: 'usdc-payment', chain: 'XRPL', network: 'mainnet', baseAsset: 'USDC', quoteCurrency: 'EUR',
            pairing: 'USDC/EUR', exchangeRate: 0.92,
            amountRequested: ['currency' => '5553444300000000000000000000000000000000', 'value' => '12.50', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt'],
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: self::NOW + 200,
        );
        $view = $this->viewModel->forBlock($this->block($intent, [
            'type' => 'usdc-payment', 'network' => 'mainnet', 'amount_requested' => '12.50',
            'currency' => '5553444300000000000000000000000000000000', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt',
        ]));

        self::assertSame('USDC', $view['asset']);
        self::assertNull($view['amount_drops']);
        self::assertSame('5553444300000000000000000000000000000000', $view['currency']);
        self::assertSame('rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', $view['issuer']);
        self::assertStringContainsString('&amount=12.50&currency=5553444300000000000000000000000000000000&issuer=rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', $view['payment_uri']);
        self::assertSame('https://livenet.xrpl.org/transactions/', $view['explorer_base']);
        self::assertFalse($view['is_testnet']);
    }

    /**
     * A Xahau order is native like XRP (drops, no issuer), named by its chain, with Xahau's
     * explorer and a payment request that names the network so Xaman offers to switch.
     */
    public function testAXahauOrderIsNamedByItsChain(): void
    {
        $intent = PaymentIntent::quote(
            type: 'xahau-xah-payment', chain: 'XAHAU', network: 'testnet', baseAsset: 'XAH', quoteCurrency: 'EUR',
            pairing: 'XAH/EUR', exchangeRate: 0.0091, amountRequested: 109.89011,
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: self::NOW + 200,
        );
        $view = $this->viewModel->forBlock($this->block($intent, [
            'type' => 'xahau-xah-payment', 'network' => 'testnet', 'amount_requested' => '109.89011',
        ]));

        self::assertSame('XAH', $view['asset']);
        self::assertSame('XAHAU', $view['chain']);
        self::assertSame('Xahau', $view['chain_label']);
        self::assertSame('109890110', $view['amount_drops']);
        self::assertNull($view['issuer']);
        self::assertSame('https://explorer.xahau-test.net/tx/', $view['explorer_base']);
        self::assertStringContainsString('&amount=109.89011', $view['payment_uri']);
        self::assertStringContainsString('network=XAHAUTESTNET', $view['payment_uri']);
    }

    public function testTheRateIsAPlainDecimalAndTheOnlyFormattedNumber(): void
    {
        self::assertSame('1.201763', $this->viewModel->rate(1.2017633333333));
        self::assertSame('0.00001', $this->viewModel->rate(0.00001));
        self::assertSame('2', $this->viewModel->rate(2.0));
    }

    /**
     * The time the amount is guaranteed, in the form the page script writes into the same place
     * every second. Without JavaScript this is what the customer reads in front of "minutes".
     *
     * @dataProvider times
     */
    #[DataProvider('times')]
    public function testTheTimeLeftReadsInMinutesAndSeconds(?int $secondsLeft, string $shown): void
    {
        self::assertSame($shown, $this->viewModel->countdown($secondsLeft));
    }

    /**
     * @return array<string, array{0: int|null, 1: string}>
     */
    public static function times(): array
    {
        return [
            '260 seconds' => [260, '4:20'],
            'under a minute' => [59, '0:59'],
            'one second' => [1, '0:01'],
            'exactly a minute' => [60, '1:00'],
            'one second past a minute' => [61, '1:01'],
            'a quarter of an hour' => [900, '15:00'],
            'an hour' => [3600, '60:00'],
            'none left' => [0, '0:00'],
            'past' => [-5, '0:00'],
            'not known' => [null, '0:00'],
        ];
    }

    /**
     * The template puts the view model's minutes and seconds into [data-ld-countdown], not the
     * seconds the script counts down from.
     */
    public function testTheTemplateShowsTheTimeLeftInMinutesAndSeconds(): void
    {
        $template = (string) file_get_contents(self::TEMPLATE);

        self::assertSame(1, preg_match_all('#<strong data-ld-countdown>\' \. (.+?) \. \'</strong>#', $template, $matches));
        self::assertSame('$escaper->escapeHtml($v[\'countdown\'])', $matches[1][0]);
    }

    /**
     * What the shipped script writes into [data-ld-countdown] every second: whole minutes, a
     * colon, the seconds with two digits. The server's value has to be in the same form.
     */
    public function testTheScriptWritesMinutesAndSecondsIntoTheSamePlace(): void
    {
        $script = (string) file_get_contents(self::SCRIPT);

        self::assertMatchesRegularExpression(
            '/"\[data-ld-countdown\]".{0,200}?(\w+)=Math\.floor\((\w+)\/60\),(\w+)=\2%60;'
            . '\w+\.textContent=\1\+":"\+\(\3<10\?"0":""\)\+\3/',
            $script,
            'payment-ui writes the countdown in another form now: change countdown() and this test with it'
        );
    }

    public function testTheStoreLogoFallsBackToTheThemesAndTheMonogramIsTheFirstLetter(): void
    {
        $this->store->method('getName')->willReturn('öko-laden');
        $view = $this->viewModel->forBlock($this->block($this->xrpIntent(1.0, self::NOW + 200), ['amount_requested' => '1']));

        self::assertSame('shop', $view['logo']['mode']);
        self::assertSame('https://shop.test/static/images/logo.svg', $view['logo']['url']);
        self::assertSame('Ö', $view['logo']['monogram']);
        self::assertSame('·', $this->viewModel->monogram('  '));
    }

    public function testTheWalletIsToldTheConfiguredFaviconElseTheThemes(): void
    {
        $view = $this->viewModel->forBlock($this->block($this->xrpIntent(1.0, self::NOW + 200), ['amount_requested' => '1']));
        self::assertSame('https://shop.test/static/Magento_Theme/favicon.ico', $view['shop_icon']);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn ($path) => $path === 'design/head/shortcut_icon' ? 'stores/1/shop.png' : ''
        );
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(fn ($path) => 'https://shop.test/' . $path);
        $urlBuilder->method('getBaseUrl')->willReturn('https://shop.test/media/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->store);
        $viewModel = new PaymentPage(
            $this->config,
            $scopeConfig,
            $this->createMock(PriceCurrencyInterface::class),
            $urlBuilder,
            $this->createMock(Repository::class),
            $storeManager,
            new Explorer(),
            new QrCode()
        );

        $view = $viewModel->forBlock($this->block($this->xrpIntent(1.0, self::NOW + 200), ['amount_requested' => '1']));
        self::assertSame('https://shop.test/media/favicon/stores/1/shop.png', $view['shop_icon']);
    }

    private function xrpIntent(float $amount, ?int $expiry): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 1.27, amountRequested: $amount,
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: $expiry,
        );
    }

    /**
     * @param array<string, mixed> $info the DTO's values that matter for the case
     */
    /**
     * The page for an order the core could not price carries the shop's frame and the way
     * back to the payment page - and nothing that could be paid.
     */
    public function testThePriceUnavailablePageHasNoPaymentData(): void
    {
        $this->store->method('getName')->willReturn('Shop');
        $block = $this->getMockBuilder(Template::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $block->setData('order_number', '000000042');
        $block->setData('page_url', 'https://shop.test/ledger-direct/payment/index/id/42/key/K');

        $view = $this->viewModel->forUnavailable($block);

        self::assertSame('000000042', $view['order_number']);
        self::assertSame('https://shop.test/ledger-direct/payment/index/id/42/key/K', $view['page_url']);
        self::assertSame('Shop', $view['store_name']);
        self::assertSame('#1f5eff', $view['accent']);
        foreach (['amount', 'destination_account', 'destination_tag', 'payment_uri', 'rate_display', 'state'] as $key) {
            self::assertArrayNotHasKey($key, $view);
        }
    }

    /**
     * LD-0095: the notice while a refund holds the order. The harness reads its state from
     * data-ld-refund-notice; without data-ld-page the page script does not start, so nothing
     * polls, and there is nothing on it to pay with.
     *
     * @dataProvider holds
     */
    #[DataProvider('holds')]
    public function testTheRefundNoticeSaysWhichAndHasNothingToPayWith(string $hold, string $sentence): void
    {
        $this->store->method('getName')->willReturn('Shop');
        $block = $this->getMockBuilder(Template::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $block->setData('view_model', $this->viewModel);
        $block->setData('order_number', '000000042');
        $block->setData('refund_hold', $hold);
        $block->setData('order_url', 'https://shop.test/sales/guest/view');
        $escaper = $this->createStub(Escaper::class);
        foreach (['escapeHtml', 'escapeHtmlAttr', 'escapeUrl'] as $method) {
            $escaper->method($method)->willReturnCallback(static fn ($text): string => htmlspecialchars((string) $text));
        }

        $html = (static function (Template $block, Escaper $escaper): string {
            ob_start();
            include __DIR__ . '/../../../view/frontend/templates/payment/refund-notice.phtml';

            return (string) ob_get_clean();
        })($block, $escaper);

        self::assertStringContainsString('data-ld-refund-notice="' . $hold . '"', $html);
        self::assertStringContainsString($sentence, $html);
        self::assertStringContainsString('href="https://shop.test/sales/guest/view"', $html);
        foreach (['data-ld-page', 'data-ld-poll', 'ld-qr', 'rHKho', 'destination', 'refresh'] as $absent) {
            self::assertStringNotContainsString($absent, $html);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function holds(): array
    {
        return [
            'open' => [PaymentStatus::HOLD_OPEN, 'LedgerDirect.paymentPage.refundOpen'],
            'executed' => [PaymentStatus::HOLD_EXECUTED, 'LedgerDirect.paymentPage.refundExecuted'],
        ];
    }

    private function block(PaymentIntent $intent, array $info): Template
    {
        $dto = $this->createMock(XrpPaymentInterface::class);
        $dto->method('getType')->willReturn($info['type'] ?? 'xrp-payment');
        $dto->method('getNetwork')->willReturn($info['network'] ?? 'testnet');
        $dto->method('getAmountRequested')->willReturn($info['amount_requested']);
        $dto->method('getAmountPaid')->willReturn($info['amount_paid'] ?? null);
        $dto->method('getAmountOutstanding')->willReturn($info['amount_outstanding'] ?? null);
        $dto->method('getIssuer')->willReturn($info['issuer'] ?? null);
        $dto->method('getCurrency')->willReturn($info['currency'] ?? null);
        $dto->method('getDestinationAccount')->willReturn(self::ACCOUNT);
        $dto->method('getDestinationTag')->willReturn(123456);
        $dto->method('getExchangeRate')->willReturn(1.27);
        $dto->method('getPrice')->willReturn(1.0);
        $dto->method('getCurrencyCode')->willReturn('EUR');
        $dto->method('getOrderNumber')->willReturn('000000042');
        $dto->method('getOrderId')->willReturn(42);

        $block = $this->getMockBuilder(Template::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $block->setData('payment_info', $dto);
        $block->setData('payment_intent', $intent);
        $block->setData('payment_status', PaymentStatus::fromIntent($intent, new SettlementPolicy(), self::NOW));
        $block->setData('has_expiry', $intent->expiry !== null);
        $block->setData('poll_url', 'https://shop.test/ledger-direct/payment/status/id/42/key/k');
        $block->setData('refresh_url', 'https://shop.test/ledger-direct/payment/refresh');
        $block->setData('page_url', 'https://shop.test/ledger-direct/payment/index/id/42/key/k');
        $block->setData('redirect_url', 'https://shop.test/sales/guest/view');
        $block->setData('access_key', 'k');
        $block->setData('form_key', 'f');

        return $block;
    }
}
