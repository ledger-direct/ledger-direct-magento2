<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Controller\Adminhtml\Payments;

use Hardcastle\LedgerDirect\Block\Adminhtml\Order\View\Tab\ReceivedPayments;
use Hardcastle\LedgerDirect\Controller\Adminhtml\Payments\Refresh;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use InvalidArgumentException;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * "Refresh" syncs the order's receiving account, throttled, and leads back to the tab with a
 * message per answer (POST, form key, the right to view orders; LD-0054)
 */
class RefreshTest extends TestCase
{
    /** @var PaymentIntent|InvalidArgumentException|null */
    private $intent;

    /** @var string|RuntimeException what the facade's refresh() answers */
    private $sync = OrderPaymentService::SYNC_DONE;

    /** @var PaymentIntent[] */
    private array $refreshed = [];

    /** @var array<int, array{0: string, 1: string}> type and text */
    private array $messages = [];

    /** @var array{0: string, 1: array}|null */
    private ?array $path = null;

    protected function setUp(): void
    {
        $this->intent = PaymentIntent::fromArray([
            'schema_version' => 1, 'type' => 'xrp-payment', 'chain' => 'XRPL', 'network' => 'testnet',
            'base_asset' => 'XRP', 'quote_currency' => 'EUR', 'pairing' => 'XRP/EUR', 'exchange_rate' => 8.3,
            'amount_requested' => 1.5, 'destination_account' => 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            'destination_tag' => 31337,
        ]);
    }

    /**
     * A POST action without its own CSRF rule, so Magento checks the form key and the URL's key
     * before it runs; whoever may view orders may send it
     */
    public function testItIsAPostOnlyActionForWhoeverMayViewOrders(): void
    {
        $controller = $this->controller('42');

        $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
        $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
        $this->assertNotInstanceOf(CsrfAwareActionInterface::class, $controller);
        $this->assertSame('Magento_Sales::actions_view', Refresh::ADMIN_RESOURCE);
        $this->assertSame(ReceivedPayments::RESOURCE, Refresh::ADMIN_RESOURCE);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function answers(): array
    {
        return [
            'synced' => [OrderPaymentService::SYNC_DONE, 'success'],
            'throttled' => [OrderPaymentService::SYNC_THROTTLED, 'notice'],
            'failed' => [OrderPaymentService::SYNC_FAILED, 'warning'],
        ];
    }

    /**
     * @dataProvider answers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testEachAnswerIsSaidAndTheTabOpensAgain(string $sync, string $type): void
    {
        $this->sync = $sync;

        $this->assertInstanceOf(Redirect::class, $this->controller('42')->execute());

        $this->assertSame([$this->intent], $this->refreshed);
        $this->assertSame([$type], array_column($this->messages, 0));
        $this->assertSame(['sales/order/view', ['order_id' => 42, 'active_tab' => ReceivedPayments::TAB]], $this->path);
    }

    public function testTheThreeAnswersReadDifferently(): void
    {
        $texts = [];
        foreach (self::answers() as [$sync]) {
            $this->sync = $sync;
            $this->messages = [];
            $this->controller('42')->execute();
            $texts[] = $this->messages[0][1];
        }

        $this->assertCount(3, array_unique($texts));
    }

    public function testASyncThatThrowsIsSaidAsFailed(): void
    {
        $this->sync = new RuntimeException('cache unavailable');

        $this->controller('42')->execute();

        $this->assertSame(['warning'], array_column($this->messages, 0));
    }

    /**
     * Without an order, or a readable record on a chain with refunds, nothing is synced
     */
    public function testNothingIsSyncedWithoutARecordToSyncFor(): void
    {
        foreach (['0', '42abc', '', '7'] as $id) {
            $this->controller($id)->execute();
            $this->assertSame(['sales/order/', []], $this->path, $id);
        }
        $this->controller(null)->execute();

        $this->intent = null;
        $this->controller('42')->execute();
        $this->assertSame('sales/order/view', $this->path[0]);

        $this->intent = new InvalidArgumentException('Missing schema_version');
        $this->controller('42')->execute();

        $this->assertSame([], $this->refreshed);
        $this->assertSame(array_fill(0, 7, 'error'), array_column($this->messages, 0));
    }

    private function controller(?string $orderId): Refresh
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name) => $name === 'order_id' ? $orderId : null
        );
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function (string $path, array $params = []) use ($redirect) {
            $this->path = [$path, $params];

            return $redirect;
        });
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $messages = $this->createStub(ManagerInterface::class);
        foreach (['success', 'notice', 'warning', 'error'] as $type) {
            $messages->method('add' . ucfirst($type) . 'Message')->willReturnCallback(
                function ($text) use ($type, $messages) {
                    $this->messages[] = [$type, (string) $text];

                    return $messages;
                }
            );
        }
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getAuthorization')->willReturn($this->createStub(AuthorizationInterface::class));

        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('getOrderById')->willReturnCallback(
            static fn (int $id): OrderInterface => $id === 42 ? $order : throw new NoSuchEntityException(__('no such order'))
        );
        $orderPayments->method('readPaymentIntent')->willReturnCallback(
            fn (): ?PaymentIntent => $this->intent instanceof InvalidArgumentException ? throw $this->intent : $this->intent
        );
        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturnCallback(static fn (string $chain): bool => $chain !== 'STELLAR');
        $facade->method('refresh')->willReturnCallback(function (PaymentIntent $intent): string {
            $this->refreshed[] = $intent;

            return $this->sync instanceof RuntimeException ? throw $this->sync : $this->sync;
        });

        return new Refresh($context, $orderPayments, $facade, new NullLogger());
    }
}
