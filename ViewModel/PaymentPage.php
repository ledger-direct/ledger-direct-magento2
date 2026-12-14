<?php declare(strict_types=1);
/**
 * Copyright (c) Alexander Busse | Hardcastle Technologies.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Hardcastle\LedgerDirect\ViewModel;

use Hardcastle\LedgerDirect\Api\Data\XrpPaymentInterface;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\PaymentUri;
use Hardcastle\LedgerDirect\Core\Presentation\AccentColor;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplAmount;
use Hardcastle\LedgerDirect\Helper\SystemConfig;
use Hardcastle\LedgerDirect\Model\Config\Source\LogoMode;
use Hardcastle\LedgerDirect\Model\Explorer;
use Hardcastle\LedgerDirect\Model\QrCode;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Turns what the controller hands the block into the plain values the payment page
 * renders - the presenter behind view/frontend/templates/payment/index.phtml.
 *
 * Every amount is the core's plain decimal as the DTO carries it (amount requested,
 * paid, outstanding); nothing here rounds. The one computation is the progress bar's
 * width, never shown as a number, and the two formattings are the exchange rate's and
 * the time left's, neither an amount. The payment request behind the QR code and the accent rule
 * come from the core (PaymentUri, AccentColor), so every LedgerDirect plugin renders
 * the same request and applies the same rule.
 */
class PaymentPage implements ArgumentInterface
{
    /**
     * How many decimals the exchange rate is shown with - an oracle average with a
     * float tail, cosmetic beyond a few places.
     */
    private const RATE_DECIMALS = 6;

    /**
     * @var SystemConfig
     */
    private SystemConfig $config;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var PriceCurrencyInterface
     */
    private PriceCurrencyInterface $priceCurrency;

    /**
     * @var UrlInterface
     */
    private UrlInterface $urlBuilder;

    /**
     * @var AssetRepository
     */
    private AssetRepository $assetRepository;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var Explorer
     */
    private Explorer $explorer;

    /**
     * @var QrCode
     */
    private QrCode $qrCode;

    /**
     * @param SystemConfig $config
     * @param ScopeConfigInterface $scopeConfig
     * @param PriceCurrencyInterface $priceCurrency
     * @param UrlInterface $urlBuilder
     * @param AssetRepository $assetRepository
     * @param StoreManagerInterface $storeManager
     * @param Explorer $explorer
     * @param QrCode $qrCode
     */
    public function __construct(
        SystemConfig $config,
        ScopeConfigInterface $scopeConfig,
        PriceCurrencyInterface $priceCurrency,
        UrlInterface $urlBuilder,
        AssetRepository $assetRepository,
        StoreManagerInterface $storeManager,
        Explorer $explorer,
        QrCode $qrCode
    ) {
        $this->config = $config;
        $this->scopeConfig = $scopeConfig;
        $this->priceCurrency = $priceCurrency;
        $this->urlBuilder = $urlBuilder;
        $this->assetRepository = $assetRepository;
        $this->storeManager = $storeManager;
        $this->explorer = $explorer;
        $this->qrCode = $qrCode;
    }

    /**
     * Everything the template renders, from the data the controller set on the block
     *
     * @param Template $block
     * @return array<string, mixed>
     */
    public function forBlock(Template $block): array
    {
        /** @var XrpPaymentInterface $info */
        $info = $block->getData('payment_info');
        /** @var PaymentIntent $intent */
        $intent = $block->getData('payment_intent');
        /** @var PaymentStatus $status */
        $status = $block->getData('payment_status');

        $state = $status->state();
        $amountRequested = $info->getAmountRequested();
        $amountPaid = $info->getAmountPaid();
        $shortfall = $info->getAmountOutstanding();
        // The asset from the catalogue, by the intent's type; a native asset is paid in drops.
        [$chain, $asset] = ChainCatalog::forType($info->getType()) ?? [ChainCatalog::chain(ChainCatalog::XRPL), null];
        $isToken = $asset === null || !$asset->native;
        $amountDue = $state === PaymentStatus::PARTIAL && $shortfall !== null ? $shortfall : $amountRequested;
        $paymentUri = PaymentUri::forIntent($intent, $amountDue);
        $storeName = $this->storeName();

        return [
            'state' => $state,
            'seconds_left' => $status->secondsLeft,
            'countdown' => $this->countdown($status->secondsLeft),
            'has_expiry' => (bool) $block->getData('has_expiry'),
            'quote_seconds' => $this->config->getQuoteExpirySeconds(),
            'asset' => $asset?->code ?? 'XRP',
            'chain' => $chain->chain,
            'chain_label' => $chain->label,
            'network' => $info->getNetwork(),
            'is_testnet' => $info->getNetwork() !== 'mainnet',
            'explorer_base' => $this->explorer->transactionBase($chain->chain, $info->getNetwork()),
            'destination_account' => $info->getDestinationAccount(),
            'destination_tag' => $info->getDestinationTag(),
            'issuer' => $isToken ? (string) $info->getIssuer() : null,
            'currency' => $isToken ? (string) $info->getCurrency() : null,
            'amount' => $amountRequested,
            'amount_paid' => $amountPaid,
            'shortfall' => $shortfall,
            'amount_due' => $amountDue,
            'amount_drops' => $isToken ? null : XrplAmount::xrpToDrops($amountDue),
            'payment_uri' => $paymentUri,
            'qr_data_uri' => $this->qrCode->dataUri($paymentUri),
            'paid_share' => $this->paidShare($amountPaid, $amountRequested, $state),
            'rate_display' => $this->rate($info->getExchangeRate()),
            'currency_code' => $info->getCurrencyCode(),
            'fiat_display' => (string) $this->priceCurrency->format(
                $info->getPrice(),
                false,
                PriceCurrencyInterface::DEFAULT_PRECISION,
                null,
                $info->getCurrencyCode()
            ),
            'order_number' => $info->getOrderNumber(),
            'store_name' => $storeName,
            'accent' => AccentColor::sanitize($this->config->getPaymentPageAccentColor()),
            'logo' => $this->logo($storeName),
            'xaman_key' => $this->config->getXamanApiKey(),
            'wc_project' => $this->config->getWalletConnectProjectId(),
            'shop_icon' => $this->storeFaviconUrl(),
            'poll_url' => (string) $block->getData('poll_url'),
            'refresh_url' => (string) $block->getData('refresh_url'),
            'page_url' => (string) $block->getData('page_url'),
            'redirect_url' => (string) $block->getData('redirect_url'),
            'home_url' => $this->urlBuilder->getUrl(''),
            'cart_url' => $this->urlBuilder->getUrl('checkout/cart'),
            'access_key' => (string) $block->getData('access_key'),
            'form_key' => (string) $block->getData('form_key'),
            'requote_failed' => (bool) $block->getData('requote_failed'),
            'order_id' => $info->getOrderId(),
        ];
    }

    /**
     * What the "price unavailable" page renders: the shop's frame and the way back, no payment data
     *
     * @param Template $block
     * @return array<string, mixed>
     */
    public function forUnavailable(Template $block): array
    {
        $storeName = $this->storeName();

        return [
            'order_number' => (string) $block->getData('order_number'),
            'page_url' => (string) $block->getData('page_url'),
            'store_name' => $storeName,
            'accent' => AccentColor::sanitize($this->config->getPaymentPageAccentColor()),
            'logo' => $this->logo($storeName),
            'home_url' => $this->urlBuilder->getUrl(''),
            'cart_url' => $this->urlBuilder->getUrl('checkout/cart'),
        ];
    }

    /**
     * The notice in place of the payment page while a refund holds the order
     *
     * The frame of forUnavailable(), which of the two sentences applies and where the order is.
     * No amount, account, tag or payment request: nothing on it can be paid.
     *
     * @param Template $block
     * @return array<string, mixed>
     */
    public function forRefundNotice(Template $block): array
    {
        return $this->forUnavailable($block) + [
            'hold' => $block->getData('refund_hold') === PaymentStatus::HOLD_EXECUTED
                ? PaymentStatus::HOLD_EXECUTED
                : PaymentStatus::HOLD_OPEN,
            'order_url' => (string) $block->getData('order_url'),
        ];
    }

    /**
     * The exchange rate as a plain decimal: at most six places, no trailing zeros, no exponent
     *
     * @param float $rate
     * @return string
     */
    public function rate(float $rate): string
    {
        $decimal = number_format($rate, self::RATE_DECIMALS, '.', '');

        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    /**
     * The time the amount is guaranteed, as the page script writes it into [data-ld-countdown]
     *
     * Whole minutes, a colon, the seconds with two digits (260 is "4:20"). None left, or no
     * expiry known, is "0:00".
     *
     * @param int|null $secondsLeft
     * @return string
     */
    public function countdown(?int $secondsLeft): string
    {
        $seconds = max(0, $secondsLeft ?? 0);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * The progress bar's width in whole per cent - only a partial payment has one
     *
     * @param string|null $amountPaid
     * @param string $amountRequested
     * @param string $state
     * @return int
     */
    private function paidShare(?string $amountPaid, string $amountRequested, string $state): int
    {
        if ($state !== PaymentStatus::PARTIAL || $amountPaid === null || (float) $amountRequested <= 0.0) {
            return 0;
        }

        return (int) max(0, min(100, floor((float) $amountPaid / (float) $amountRequested * 100)));
    }

    /**
     * Which logo the header shows: the store's, an uploaded one, or a monogram.
     *
     * The uploaded picture is resolved below media/ledger_direct/logo only - never from
     * a URL a merchant typed. When it cannot be resolved, the monogram takes over.
     *
     * @param string $storeName
     * @return array{mode: string, url: string|null, monogram: string}
     */
    private function logo(string $storeName): array
    {
        $mode = $this->config->getPaymentPageLogoMode();
        $url = null;

        if ($mode === LogoMode::SHOP) {
            $url = $this->storeLogoUrl();
        } elseif ($mode === LogoMode::CUSTOM) {
            $file = $this->config->getPaymentPageLogoFile();
            $isSafe = $file !== '' && preg_match('#^[A-Za-z0-9._/-]+$#', $file) === 1 && !str_contains($file, '..');
            $url = $isSafe ? $this->mediaUrl('ledger_direct/logo/' . $file) : null;
        }

        if ($url === null && $mode !== LogoMode::NONE) {
            $mode = LogoMode::NONE;
        }

        return [
            'mode' => $mode,
            'url' => $url,
            'monogram' => $this->monogram($storeName),
        ];
    }

    /**
     * The store's own logo: the uploaded one from design/header/logo_src, else the theme's
     *
     * @return string|null
     */
    private function storeLogoUrl(): ?string
    {
        $configured = (string) $this->scopeConfig->getValue(
            'design/header/logo_src',
            ScopeInterface::SCOPE_STORE
        );

        if ($configured !== '') {
            return $this->mediaUrl('logo/' . $configured);
        }

        try {
            return $this->assetRepository->getUrl('images/logo.svg');
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * The store's favicon, which a WalletConnect wallet shows next to the shop's name: the uploaded one from
     * design/head/shortcut_icon (below media/favicon, Magento's upload directory), else the theme's, the same
     * fallback Magento's page head uses
     *
     * @return string|null
     */
    private function storeFaviconUrl(): ?string
    {
        $configured = (string) $this->scopeConfig->getValue(
            'design/head/shortcut_icon',
            ScopeInterface::SCOPE_STORE
        );

        if ($configured !== '') {
            return $this->mediaUrl('favicon/' . $configured);
        }

        try {
            return $this->assetRepository->getUrl('Magento_Theme::favicon.ico');
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * A URL below the media directory
     *
     * @param string $path
     * @return string
     */
    private function mediaUrl(string $path): string
    {
        return $this->urlBuilder->getBaseUrl(['_type' => UrlInterface::URL_TYPE_MEDIA]) . $path;
    }

    /**
     * The store's name as customers see it
     *
     * @return string
     */
    private function storeName(): string
    {
        $configured = trim((string) $this->scopeConfig->getValue(
            'general/store_information/name',
            ScopeInterface::SCOPE_STORE
        ));

        if ($configured !== '') {
            return $configured;
        }

        try {
            return (string) $this->storeManager->getStore()->getName();
        } catch (\Throwable $exception) {
            return '';
        }
    }

    /**
     * The first letter of the store name, upper-cased, multibyte-safe; a placeholder when there is none
     *
     * @param string $storeName
     * @return string
     */
    public function monogram(string $storeName): string
    {
        $trimmed = trim($storeName);

        if ($trimmed === '') {
            return '·';
        }

        return mb_strtoupper(mb_substr($trimmed, 0, 1));
    }
}
