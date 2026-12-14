<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Model\ChainServices;
use Hardcastle\LedgerDirect\Model\RefundServices;
use Hardcastle\LedgerDirect\Tests\Mock\Http\StubHttpClient;
use Magento\Framework\App\DeploymentConfig;

/**
 * The core's refund services for the XRP Ledger and Xahau over tables in memory and a node stub
 */
trait InMemoryRefundServices
{
    /**
     * @param array<string, RefundRepositoryInterface> $refunds by chain
     * @param array<string, InMemoryXrplTransactionRepository> $payments by chain
     */
    private function inMemoryRefundServices(
        array $refunds,
        array $payments = [],
        ?RecordingLogger $logger = null,
        ?StubHttpClient $http = null
    ): RefundServices {
        $logger ??= new RecordingLogger();
        $http ??= new StubHttpClient();
        $cache = new InMemoryCache();
        $factory = new HttpFactory();
        $clients = $reconcilers = $throttles = [];
        foreach (array_keys($refunds) as $chain) {
            $payments[$chain] ??= new InMemoryXrplTransactionRepository();
            $clients[$chain] = new XrplClient($http, $factory, $factory, $chain);
            $reconcilers[$chain] = new RefundReconciler($clients[$chain], $refunds[$chain], $logger, null, $cache, $chain);
            $throttles[$chain] = new SyncThrottle($cache, $logger, chain: $chain, purpose: 'refund');
        }

        return new RefundServices(
            new ChainServices($clients, [], [], []),
            $this->createStub(DeploymentConfig::class),
            $logger,
            $payments,
            $refunds,
            $reconcilers,
            $throttles
        );
    }
}
