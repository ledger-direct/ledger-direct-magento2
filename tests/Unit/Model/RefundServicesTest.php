<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Model;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use InvalidArgumentException;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * RefundServices builds each chain's RefundService from that chain's parts, once, with the
 * reconciler etc/di.xml gives it and a reference key derived from crypt/key.
 */
class RefundServicesTest extends TestCase
{
    /** Not a real key; only its shape matters. */
    private const CRYPT_KEY = 'base64AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    /** @var array<string, array<string, object>> */
    private array $parts = [];

    /**
     * @return iterable<string, array{string}>
     */
    public static function chains(): iterable
    {
        yield 'XRPL' => ['XRPL'];
        yield 'XAHAU' => ['XAHAU'];
    }

    /**
     * @dataProvider chains
     */
    #[DataProvider('chains')]
    public function testTheServiceOfAChainIsBuiltOnceFromThatChainsParts(string $chain): void
    {
        $services = $this->services(self::CRYPT_KEY);

        $service = $services->service($chain);

        $this->assertSame($service, $services->service($chain));
        $this->assertSame($chain, self::property($service, 'chain'));
        $this->assertSame($this->parts['clients'][$chain], self::property($service, 'client'));
        $this->assertSame($this->parts['refunds'][$chain], self::property($service, 'refunds'));
        $this->assertSame($this->parts['refunds'][$chain], $services->repository($chain));
        // The service cancels with the reconciler the scheduled task will use, the one with a cache.
        $this->assertSame($this->parts['reconcilers'][$chain], self::property($service, 'reconciler'));
        $this->assertSame($this->parts['reconcilers'][$chain], $services->reconciler($chain));
        $this->assertSame($this->parts['throttles'][$chain], $services->throttle($chain));
        $this->assertSame(
            $this->parts['transactions'][$chain],
            self::property(self::property($service, 'receivedPayments'), 'transactions')
        );
        $this->assertSame($this->parts['transactions'][$chain], $services->transactions($chain));
        $this->assertSame(['XRPL', 'XAHAU'], $services->chains());
    }

    /**
     * Derived from the first key: a key change appends one and keeps the first, so the references
     * of earlier refunds can still be derived. The key itself is never handed on.
     */
    public function testReferencesAreDerivedFromTheFirstCryptKey(): void
    {
        $expected = hash_hmac('sha256', 'ledger-direct-refund-reference-v1', self::CRYPT_KEY);

        $one = $this->services(self::CRYPT_KEY)->service('XRPL');
        $rotated = $this->services(self::CRYPT_KEY . "\n" . 'base64BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB')->service('XAHAU');

        $this->assertSame($expected, self::property($one, 'referenceKey'));
        $this->assertSame($expected, self::property($rotated, 'referenceKey'));
        $this->assertNotSame(self::CRYPT_KEY, self::property($one, 'referenceKey'));
    }

    public function testWithoutACryptKeyReferencesAreRandom(): void
    {
        $this->assertNull(self::property($this->services(null)->service('XRPL'), 'referenceKey'));
    }

    public function testAChainWithoutRefundServicesIsAWiringMistake(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->services(self::CRYPT_KEY)->repository('STELLAR');
    }

    private function services(?string $cryptKey): RefundServices
    {
        $http = new StubHttpClient();
        $httpFactory = new HttpFactory();
        $cache = new InMemoryCache();
        $logger = new NullLogger();
        $this->parts = [];
        foreach (['XRPL', 'XAHAU'] as $chain) {
            $client = new XrplClient($http, $httpFactory, $httpFactory, $chain);
            $refunds = new InMemoryRefundRepository($chain);
            $this->parts['clients'][$chain] = $client;
            $this->parts['refunds'][$chain] = $refunds;
            $this->parts['transactions'][$chain] = $this->createStub(XrplTransactionRepositoryInterface::class);
            $this->parts['reconcilers'][$chain] = new RefundReconciler($client, $refunds, $logger, null, $cache, $chain);
            $this->parts['throttles'][$chain] = new SyncThrottle($cache, $logger, chain: $chain, purpose: 'refund');
        }

        $deploymentConfig = $this->createStub(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(
            static fn (string $path): ?string => $path === 'crypt/key' ? $cryptKey : null
        );

        return new RefundServices(
            new ChainServices($this->parts['clients'], [], [], []),
            $deploymentConfig,
            $logger,
            $this->parts['transactions'],
            $this->parts['refunds'],
            $this->parts['reconcilers'],
            $this->parts['throttles']
        );
    }

    private static function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }
}
