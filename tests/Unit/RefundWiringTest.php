<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit;

use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundSchema;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Hardcastle\LedgerDirect\Port\MagentoRefundRepository;
use Hardcastle\LedgerDirect\Port\MagentoXrplTransactionRepository;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The refund services are wired in etc/di.xml, once per chain. The same `r…` address can pay
 * refunds on both chains, so every part of a chain's set has to be that chain's: a Xahau refund
 * service on the XRP Ledger's node would look for the payment on the wrong ledger, and on the XRP
 * Ledger's table it would count the wrong refunds against a payment's amount. Nothing would fail.
 *
 * Read from the XML the way Magento merges it: a virtual type takes the arguments of its class's
 * <type> and overrides them, so a Xahau type that leaves out an argument gets the XRP Ledger's.
 * Magento also ignores an argument whose name is no constructor parameter and keeps the default,
 * which for `chain` is the XRP Ledger.
 */
class RefundWiringTest extends TestCase
{
    private const CACHE = 'Hardcastle\\LedgerDirect\\Model\\Cache\\RateCache';

    private ?SimpleXMLElement $di = null;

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
    public function testEveryPartOfAChainsRefundServicesIsThatChains(string $chain): void
    {
        $services = $this->argumentsOf(RefundServices::class);
        $chainServices = $this->argumentsOf(ChainServices::class);

        $refunds = $services['refundRepositories'][$chain] ?? '';
        $this->assertSame([MagentoRefundRepository::class, $chain], $this->classAndChain($refunds), 'refund table');
        $this->assertArrayNotHasKey('table', $this->argumentsOf($refunds), 'the table follows from the chain');

        $transactions = $services['transactionRepositories'][$chain] ?? '';
        $this->assertSame(
            [MagentoXrplTransactionRepository::class, $chain],
            $this->classAndChain($transactions),
            'transaction table'
        );

        $reconciler = $services['reconcilers'][$chain] ?? '';
        $this->assertSame([RefundReconciler::class, $chain], $this->classAndChain($reconciler), 'reconciler');
        $arguments = $this->argumentsOf($reconciler);
        $this->assertSame($refunds, $arguments['refunds'] ?? null, 'the reconciler reads the table the service writes');
        $this->assertSame($chainServices['clients'][$chain], $arguments['client'] ?? null, 'the payment sync\'s node');
        $this->assertSame(self::CACHE, $arguments['cache'] ?? null, 'the reconciler remembers what it read');

        $throttle = $services['throttles'][$chain] ?? '';
        $this->assertSame([SyncThrottle::class, $chain], $this->classAndChain($throttle), 'throttle');
        $this->assertSame('refund', $this->argumentsOf($throttle)['purpose'] ?? null, 'a key space of its own');
        $this->assertSame(self::CACHE, $this->argumentsOf($throttle)['cache'] ?? null);
        $this->assertNotSame($chainServices['throttles'][$chain], $throttle, 'not the payment sync\'s throttle');
    }

    public function testEveryArgumentNamesAConstructorParameter(): void
    {
        $services = $this->argumentsOf(RefundServices::class);
        $names = [RefundServices::class];
        foreach (['refundRepositories', 'transactionRepositories', 'reconcilers', 'throttles'] as $argument) {
            $this->assertSame(['XRPL', 'XAHAU'], array_keys($services[$argument] ?? []), $argument);
            array_push($names, ...array_values($services[$argument]));
        }

        foreach ($names as $name) {
            $class = $this->classOf($name);
            $parameters = array_map(
                static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                (new \ReflectionMethod($class, '__construct'))->getParameters()
            );
            $this->assertSame([], array_diff(array_keys($this->argumentsOf($name)), $parameters), $name);
        }
    }

    public function testEachChainsRepositoryWorksOnItsOwnTable(): void
    {
        $table = new \ReflectionProperty(MagentoRefundRepository::class, 'table');
        $resourceConnection = $this->createStub(ResourceConnection::class);

        $this->assertSame(RefundSchema::TABLE, $table->getValue(new MagentoRefundRepository($resourceConnection)));
        $this->assertSame(
            RefundSchema::TABLE_XAHAU,
            $table->getValue(new MagentoRefundRepository($resourceConnection, 'XAHAU'))
        );

        $this->expectException(\InvalidArgumentException::class);
        new MagentoRefundRepository($resourceConnection, 'STELLAR');
    }

    /**
     * The class behind a DI name, through any virtual types
     *
     * @param string $name
     * @return string
     */
    private function classOf(string $name): string
    {
        $virtual = $this->di()->xpath('/config/virtualType[@name="' . $name . '"]');

        return $virtual === [] ? $name : $this->classOf((string) $virtual[0]['type']);
    }

    /**
     * The class behind a DI name and the chain it is built for, its constructor's default if
     * di.xml names none
     *
     * @param string $name
     * @return array{string, string}
     */
    private function classAndChain(string $name): array
    {
        $class = $this->classOf($name);
        $chain = $this->argumentsOf($name)['chain'] ?? null;
        if ($chain === null) {
            foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
                if ($parameter->getName() === 'chain') {
                    $chain = $parameter->getDefaultValue();
                }
            }
        }

        return [$class, $chain];
    }

    /**
     * The arguments di.xml gives a DI name, merged as Magento merges them: a virtual type's over
     * those of the type it is built from
     *
     * @param string $name
     * @return array<string, string|array<string, string>>
     */
    private function argumentsOf(string $name): array
    {
        $virtual = $this->di()->xpath('/config/virtualType[@name="' . $name . '"]');
        $nodes = $virtual !== [] ? $virtual : $this->di()->xpath('/config/type[@name="' . $name . '"]');
        $inherited = $virtual !== [] ? $this->argumentsOf((string) $virtual[0]['type']) : [];

        $arguments = [];
        foreach ($nodes as $node) {
            foreach ($node->arguments->argument ?? [] as $argument) {
                if ($argument->item->count() > 0) {
                    $items = [];
                    foreach ($argument->item as $item) {
                        $items[(string) $item['name']] = trim((string) $item);
                    }
                    $arguments[(string) $argument['name']] = $items;
                } else {
                    $arguments[(string) $argument['name']] = trim((string) $argument);
                }
            }
        }

        return array_replace($inherited, $arguments);
    }

    private function di(): SimpleXMLElement
    {
        return $this->di ??= new SimpleXMLElement((string) file_get_contents(dirname(__DIR__, 2) . '/etc/di.xml'));
    }
}
