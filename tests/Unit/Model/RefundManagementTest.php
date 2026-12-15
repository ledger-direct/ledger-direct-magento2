<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model;

use Hardcastle\LedgerDirect\Api\RefundManagementInterface;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Model\RefundManagement;
use Hardcastle\LedgerDirect\Plugin\Webapi\KeepRefundAnswers;
use Hardcastle\LedgerDirect\Service\OrderPaymentService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundInput;
use Hardcastle\LedgerDirect\Tests\Mock\Refunds;
use InvalidArgumentException;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The REST routes: who may ask, what may be sent, and the words of the answers
 */
class RefundManagementTest extends TestCase
{
    use Refunds;

    private const BODY = [
        'orderId' => 42,
        'sourceHash' => 'AAAA',
        'purpose' => 'order_refund',
        'amount' => '0.10',
        'fiatAmount' => null,
        'everything' => null,
        'destination' => null,
        'destinationTag' => null,
        'destinationTagRepeat' => null,
        'ownWalletConfirmed' => true,
        'reason' => null,
    ];

    /** @var string[] what was asked of the facade and the order lookup */
    private array $asked = [];

    private int $userType = UserContextInterface::USER_TYPE_ADMIN;

    private int $userId = 7;

    private string $userName = 'm.jansen';

    private ?PaymentIntent $intent = null;

    private ?\Throwable $intentFails = null;

    private ?Refund $stored = null;

    private ?RefundRequest $request = null;

    private ?\Throwable $createFails = null;

    private ?RefundCancellation $cancellation = null;

    protected function setUp(): void
    {
        $this->intent = PaymentIntent::fromArray([
            'schema_version' => 1, 'type' => 'xrp-payment', 'chain' => 'XRPL', 'network' => 'testnet',
            'base_asset' => 'XRP', 'quote_currency' => 'EUR', 'pairing' => 'XRP/EUR', 'exchange_rate' => 2.0,
            'amount_requested' => 1.5, 'destination_account' => self::$merchant, 'destination_tag' => 31337,
        ]);
        $this->stored = self::aRefund(1);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function callers(): iterable
    {
        yield 'an integration' => [UserContextInterface::USER_TYPE_INTEGRATION, 1];
        yield 'a customer' => [UserContextInterface::USER_TYPE_CUSTOMER, 5];
        yield 'a guest' => [UserContextInterface::USER_TYPE_GUEST, 0];
        yield 'an admin token without a user' => [UserContextInterface::USER_TYPE_ADMIN, 0];
    }

    /**
     * Every route, before anything is read (D11)
     *
     * @dataProvider callers
     */
    #[DataProvider('callers')]
    public function testEveryRouteRefusesAnyoneButAnAdminUser(int $type, int $id): void
    {
        $this->userType = $type;
        $this->userId = $id;
        $id = $this->stored->id;

        foreach ($this->routes($id) as $route => $call) {
            $this->assertError(403, 'user_required', $call, $route);
        }
        $this->assertSame([], $this->asked);
    }

    public function testAnAdminUserWithoutAName(): void
    {
        $this->userName = '  ';

        $this->assertError(403, 'user_required', fn () => $this->api()->create(...self::BODY));
    }

    /**
     * The refund would record a name it cannot hold as it is; reading needs no name on record
     */
    public function testAnAdminUserWhoseNameTheRecordCannotHold(): void
    {
        $this->userName = "clerk \u{1F600}";
        $message = 'The user name has characters the refund record cannot hold.';

        foreach (['preview', 'create'] as $route) {
            try {
                $this->api()->$route(...self::BODY);
                $this->fail("$route: user_name_unsupported expected");
            } catch (WebapiException $error) {
                $this->assertSame(403, $error->getHttpCode(), $route);
                $this->assertSame($message, $error->getMessage(), $route);
                $this->assertSame(['error' => 'user_name_unsupported'], $error->getDetails(), $route);
            }
        }
        $this->assertSame([], $this->asked);
        $this->api()->status($this->stored->id);
        $this->api()->payments('42');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function numbers(): iterable
    {
        yield 'amount' => ['amount', 12.10];
        yield 'an integer amount' => ['amount', 12];
        yield 'fiat amount' => ['fiatAmount', 12.1];
        yield 'tag' => ['destinationTag', 7];
        yield 'tag repetition' => ['destinationTagRepeat', 7];
        yield 'source hash' => ['sourceHash', 1];
        yield 'destination' => ['destination', ['r']];
        yield 'reason' => ['reason', false];
        yield 'confirmation as text' => ['ownWalletConfirmed', 'true'];
        yield 'confirmation as a number' => ['ownWalletConfirmed', 1];
        yield 'everything as text' => ['everything', 'yes'];
        yield 'no source' => ['sourceHash', '  '];
        yield 'an unknown purpose' => ['purpose', 'gift'];
        yield 'no order' => ['orderId', null];
        yield 'an order id as a fraction' => ['orderId', 12.5];
        yield 'an order id as text with a fraction' => ['orderId', '12.5'];
        yield 'an order id with a line break' => ['orderId', "42\n"];
        yield 'order zero' => ['orderId', 0];
        yield 'a reason with an emoji' => ['reason', "Paid twice \u{1F600}"];
        yield 'a tag with a character outside the Basic Multilingual Plane' => ['destinationTag', "7\u{1D7D5}"];
        yield 'a hash that is not UTF-8' => ['sourceHash', "AA\xC3"];
    }

    /**
     * A typed value is text, a confirmation a boolean (LD-0092): anything else is refused before
     * the order is read, on both routes that take them
     *
     * @dataProvider numbers
     */
    #[DataProvider('numbers')]
    public function testWhatIsSentInTheWrongTypeIsRefused(string $field, mixed $value): void
    {
        $body = [$field => $value] + self::BODY;

        $this->assertError(400, 'invalid_request', fn () => $this->api()->preview(...$body), $field, ['field' => $field]);
        $this->assertError(400, 'invalid_request', fn () => $this->api()->create(...$body), $field, ['field' => $field]);
        $this->assertSame([], $this->asked);
    }

    public function testAnOrderIdMayBeANumberOrDecimalText(): void
    {
        $this->api()->preview(...self::BODY);
        $this->api()->preview(...['orderId' => '42'] + self::BODY);

        $this->assertSame(['order 42', 'request', 'preview', 'order 42', 'request', 'preview'], $this->asked);
    }

    /**
     * The user, the order's value and the reference the refund is filed under are the shop's: no
     * route takes them, and the request names the admin user of the token
     */
    public function testWhatTheShopKnowsIsNeverTakenFromTheBody(): void
    {
        $names = [];
        foreach ((new \ReflectionClass(RefundManagementInterface::class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $names[] = strtolower($parameter->getName());
            }
        }
        foreach (['createdby', 'user', 'username', 'ordervalue', 'grandtotal', 'platformreference', 'reference'] as $name) {
            $this->assertNotContains($name, $names);
        }

        $this->userName = str_repeat('ä', 100);
        $this->api()->create(...self::BODY);

        $this->assertSame(str_repeat('ä', 95), $this->request->createdBy, 'cut to 190 bytes');
        $this->assertSame(
            ['sourceHash' => 'AAAA', 'amount' => '0.10', 'ownWalletConfirmed' => true, 'everything' => false],
            [
                'sourceHash' => $this->request->sourceHash,
                'amount' => $this->request->amount,
                'ownWalletConfirmed' => $this->request->ownWalletConfirmed,
                'everything' => $this->request->everything,
            ]
        );
    }

    public function testAnOrderThatCannotBeRefundedSaysWhy(): void
    {
        $this->assertError(404, 'order_not_found', fn () => $this->api()->payments('99'));
        $this->assertError(404, 'order_not_found', fn () => $this->api()->payments('42.7'));
        $this->assertError(404, 'order_not_found', fn () => $this->api()->refresh("42\n"));

        $this->intent = null;
        $this->assertError(422, 'no_payment_record', fn () => $this->api()->payments('42'));

        $this->intentFails = new InvalidArgumentException('Missing schema_version.');
        $this->assertError(422, 'unreadable_payment_record', fn () => $this->api()->create(...self::BODY));

        $this->intentFails = null;
        $this->intent = PaymentIntent::fromArray(['chain' => 'STELLAR', 'type' => 'stellar-xlm-payment'] + self::intentArray());
        $this->assertError(422, 'refunds_not_supported', fn () => $this->api()->refresh('42'));
    }

    public function testARefusalCarriesTheCoresReasons(): void
    {
        $this->createFails = new RefundRefusedException([new RefundNotice('source_not_found', true)]);

        $this->assertError(422, 'refund_refused', fn () => $this->api()->create(...self::BODY), 'create', [
            'notices' => [['code' => 'source_not_found', 'blocks' => true, 'context' => []]],
        ]);
    }

    public function testTheAnswersCarryTheWordsOfTheOtherPlugins(): void
    {
        $api = $this->api();
        $id = $this->stored->id;

        $this->assertSame(['payments' => []], $api->payments('42'));
        $this->assertSame(['payments' => [], 'sync' => 'throttled'], $api->refresh('42'));
        $this->assertSame(['preview'], array_keys($api->preview(...self::BODY)));
        $this->assertSame(['refund', 'paymentUri'], array_keys($api->create(...self::BODY)));
        $this->assertSame(['refund', 'paymentUri', 'sync'], array_keys($api->status($id)));
        $this->assertSame('synced', $api->status($id)['sync']);
        $this->assertSame($this->stored->toArray(), $api->status($id)['refund']);
        $this->assertSame('ripple:uri', $api->status($id)['paymentUri']);
        $this->assertSame(['refund', 'paymentUri'], array_keys($api->attach($id, str_repeat('C', 64))));
    }

    public function testARefundIdIsLookedUpExactly(): void
    {
        $id = $this->stored->id;

        foreach ([strtoupper(str_pad('a', 32, '0')), substr($id, 1), $id . "\n", ' ' . $id] as $wrong) {
            $this->assertError(404, 'refund_not_found', fn () => $this->api()->status($wrong), $wrong);
        }
        $this->assertSame([], $this->asked);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function outcomes(): iterable
    {
        yield 'withdrawn' => ['cancelled', 'cancelled'];
        yield 'paid meanwhile' => ['executed', 'executed'];
        yield 'the ledger could not be read to its end' => ['incomplete', 'not_verified'];
        yield 'anything else' => ['complete', 'conflict'];
    }

    /**
     * @dataProvider outcomes
     */
    #[DataProvider('outcomes')]
    public function testCancellingSaysWhatCameOfIt(string $case, string $outcome): void
    {
        $refund = $this->stored;
        $this->stored = match ($case) {
            'cancelled' => $refund->cancelled(1_800_000_100),
            'executed' => $refund->executed(
                str_repeat('C', 64),
                22_475_200,
                1_800_000_200,
                self::$merchant,
                LedgerAmount::native('1.5'),
                Refund::MATCHED_BY_REFERENCE,
                1_800_000_200
            ),
            default => $refund,
        };
        $this->cancellation = new RefundCancellation(
            $this->stored,
            new ReconcileResult(self::$merchant, 'testnet', $case !== 'incomplete')
        );

        $answer = $this->api()->cancel($refund->id);

        $this->assertSame($outcome, $answer['outcome']);
        $this->assertSame(['refund', 'paymentUri', 'outcome'], array_keys($answer));
    }

    public function testCancellingARefundThatIsGone(): void
    {
        $this->cancellation = new RefundCancellation(null);

        $this->assertError(404, 'refund_not_found', fn () => $this->api()->cancel($this->stored->id));
    }

    public function testTheRefundAnswersReachTheClientAsTheyAre(): void
    {
        $answer = ['refund' => ['id' => 'x'], 'paymentUri' => null];
        $processor = $this->createStub(ServiceOutputProcessor::class);
        $proceed = static fn ($data) => array_values($data);
        $plugin = new KeepRefundAnswers();

        $this->assertSame(
            $answer,
            $plugin->aroundProcess($processor, $proceed, $answer, RefundManagementInterface::class, 'status')
        );
        $this->assertSame(
            [['id' => 'x'], null],
            $plugin->aroundProcess($processor, $proceed, $answer, 'Magento\Sales\Api\OrderRepositoryInterface', 'get')
        );
    }

    /**
     * Every route, called with sensible arguments
     *
     * @return array<string, callable>
     */
    private function routes(string $refundId): array
    {
        return [
            'payments' => fn () => $this->api()->payments('42'),
            'refresh' => fn () => $this->api()->refresh('42'),
            'preview' => fn () => $this->api()->preview(...self::BODY),
            'create' => fn () => $this->api()->create(...self::BODY),
            'status' => fn () => $this->api()->status($refundId),
            'cancel' => fn () => $this->api()->cancel($refundId),
            'attach' => fn () => $this->api()->attach($refundId, str_repeat('C', 64)),
        ];
    }

    /**
     * @param array<string, mixed> $more what parameters carries beside the word
     */
    private function assertError(int $code, string $word, callable $call, string $case = '', array $more = []): void
    {
        try {
            $call();
            $this->fail("$case: $word expected");
        } catch (WebapiException $error) {
            $this->assertSame($code, $error->getHttpCode(), $case);
            $this->assertSame($word, $error->getMessage(), $case);
            $this->assertSame(['error' => $word] + $more, $error->getDetails(), $case);
        }
    }

    private function api(): RefundManagement
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($this->userType);
        $userContext->method('getUserId')->willReturn($this->userId);
        $user = $this->createStub(User::class);
        $user->method('load')->willReturnSelf();
        $user->method('getUserName')->willReturn($this->userName);
        $users = $this->createStub(UserFactory::class);
        $users->method('create')->willReturn($user);

        $order = $this->createStub(OrderInterface::class);
        $orderPayments = $this->createStub(OrderPaymentService::class);
        $orderPayments->method('getOrderById')->willReturnCallback(function (int $id) use ($order): OrderInterface {
            $this->asked[] = 'order ' . $id;
            if ($id !== 42) {
                throw new NoSuchEntityException();
            }

            return $order;
        });
        $orderPayments->method('readPaymentIntent')->willReturnCallback(function (): ?PaymentIntent {
            if ($this->intentFails !== null) {
                throw $this->intentFails;
            }

            return $this->intent;
        });

        $facade = $this->createStub(RefundFacade::class);
        $facade->method('hasRefunds')->willReturnCallback(
            static fn (string $chain): bool => in_array($chain, ['XRPL', 'XAHAU'], true)
        );
        $record = function (string $name, $answer): callable {
            return function (...$arguments) use ($name, $answer) {
                $this->asked[] = $name;

                return is_callable($answer) ? $answer(...$arguments) : $answer;
            };
        };
        $facade->method('payments')->willReturnCallback($record('payments', ['payments' => []]));
        $facade->method('refresh')->willReturnCallback($record('refresh', 'throttled'));
        $facade->method('request')->willReturnCallback($record('request', function ($order, $intent, $createdBy, $typed) {
            return $this->request = new RefundRequest(
                $intent,
                '42',
                $typed['sourceHash'],
                $typed['purpose'],
                $typed['amount'],
                everything: $typed['everything'],
                ownWalletConfirmed: $typed['ownWalletConfirmed'],
                createdBy: $createdBy
            );
        }));
        $facade->method('preview')->willReturnCallback($record('preview', new RefundPreview([], null, null, null, null, null, null, false, null)));
        $facade->method('create')->willReturnCallback($record('create', function () {
            if ($this->createFails !== null) {
                throw $this->createFails;
            }

            return $this->stored;
        }));
        $facade->method('find')->willReturnCallback($record('find', fn (string $id) => $this->stored?->id === $id ? $this->stored : null));
        $facade->method('look')->willReturnCallback($record('look', fn (Refund $refund) => [$refund, 'synced']));
        $facade->method('cancel')->willReturnCallback($record('cancel', fn () => $this->cancellation));
        $facade->method('attach')->willReturnCallback($record('attach', fn (Refund $refund) => $refund));
        $facade->method('paymentUri')->willReturn('ripple:uri');

        return new RefundManagement($userContext, $users, new RefundInput($orderPayments, $facade), $facade);
    }

    /**
     * @return array<string, mixed>
     */
    private static function intentArray(): array
    {
        return ['schema_version' => 1, 'network' => 'testnet', 'base_asset' => 'XLM', 'quote_currency' => 'EUR',
            'pairing' => 'XLM/EUR', 'exchange_rate' => 2.0, 'amount_requested' => 1.5,
            'destination_account' => 'G', 'destination_tag' => 1];
    }
}
