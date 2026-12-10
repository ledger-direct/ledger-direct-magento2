<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use InvalidArgumentException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Psr\Log\LoggerInterface;

/**
 * The core's refund services, one set per chain that has refunds (the XRP Ledger and Xahau)
 *
 * The same `r…` address can pay refunds on both chains, so every part of a chain's set is that
 * chain's: its node (from ChainServices, the client the payment sync uses), its transaction and
 * refund tables, its reconciler and a sync throttle with a key space of its own. etc/di.xml builds
 * the parts and hands them in by chain.
 *
 * RefundService itself is built here, once per chain and only when asked for: it takes the key its
 * references are derived with as a string (LD-0053), and that key comes from the installation's
 * configuration, not from the DI configuration.
 */
class RefundServices
{
    /**
     * What the reference key is derived under from Magento's crypt/key. Part of the derivation:
     * never change it, or the references of earlier refunds can no longer be derived again.
     */
    private const REFERENCE_KEY_PURPOSE = 'ledger-direct-refund-reference-v1';

    /**
     * @var ChainServices
     */
    private ChainServices $chainServices;

    /**
     * @var DeploymentConfig
     */
    private DeploymentConfig $deploymentConfig;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var array<string, XrplTransactionRepositoryInterface>
     */
    private array $transactionRepositories;

    /**
     * @var array<string, RefundRepositoryInterface>
     */
    private array $refundRepositories;

    /**
     * @var array<string, RefundReconciler>
     */
    private array $reconcilers;

    /**
     * @var array<string, SyncThrottle>
     */
    private array $throttles;

    /**
     * @var array<string, RefundService>
     */
    private array $services = [];

    /**
     * @param ChainServices $chainServices the node client of each chain
     * @param DeploymentConfig $deploymentConfig where crypt/key is read from
     * @param LoggerInterface $logger
     * @param XrplTransactionRepositoryInterface[] $transactionRepositories by chain
     * @param RefundRepositoryInterface[] $refundRepositories by chain
     * @param RefundReconciler[] $reconcilers by chain
     * @param SyncThrottle[] $throttles by chain, purpose `refund`
     */
    public function __construct(
        ChainServices $chainServices,
        DeploymentConfig $deploymentConfig,
        LoggerInterface $logger,
        array $transactionRepositories,
        array $refundRepositories,
        array $reconcilers,
        array $throttles
    ) {
        $this->chainServices = $chainServices;
        $this->deploymentConfig = $deploymentConfig;
        $this->logger = $logger;
        $this->transactionRepositories = $transactionRepositories;
        $this->refundRepositories = $refundRepositories;
        $this->reconcilers = $reconcilers;
        $this->throttles = $throttles;
    }

    /**
     * The chains that have refunds
     *
     * @return string[]
     */
    public function chains(): array
    {
        return array_keys($this->refundRepositories);
    }

    /**
     * The refund service of a chain, built on first use
     *
     * @param string $chain
     * @return RefundService
     */
    public function service(string $chain): RefundService
    {
        if (!isset($this->services[$chain])) {
            $this->services[$chain] = new RefundService(
                client: $this->chainServices->client($chain),
                transactions: $this->transactions($chain),
                refunds: $this->repository($chain),
                logger: $this->logger,
                chain: $chain,
                referenceKey: $this->referenceKey(),
                reconciler: $this->reconciler($chain),
            );
        }

        return $this->services[$chain];
    }

    /**
     * The refund table of a chain
     *
     * @param string $chain
     * @return RefundRepositoryInterface
     */
    public function repository(string $chain): RefundRepositoryInterface
    {
        return $this->refundRepositories[$chain] ?? $this->unknown($chain);
    }

    /**
     * The transaction table of a chain, which the refunds of its payments are counted against
     *
     * @param string $chain
     * @return XrplTransactionRepositoryInterface
     */
    public function transactions(string $chain): XrplTransactionRepositoryInterface
    {
        return $this->transactionRepositories[$chain] ?? $this->unknown($chain);
    }

    /**
     * The reconciler of a chain
     *
     * The one its refund service cancels with, and the one to follow refunds up with.
     *
     * @param string $chain
     * @return RefundReconciler
     */
    public function reconciler(string $chain): RefundReconciler
    {
        return $this->reconcilers[$chain] ?? $this->unknown($chain);
    }

    /**
     * The sync throttle for looking at a chain's refunds, apart from the payment sync's
     *
     * @param string $chain
     * @return SyncThrottle
     */
    public function throttle(string $chain): SyncThrottle
    {
        return $this->throttles[$chain] ?? $this->unknown($chain);
    }

    /**
     * The key references are derived with, an HMAC of Magento's first crypt/key
     *
     * A key change (encryption:key:change) appends a key and keeps the first one, so references
     * stay derivable. Both chains share it; the chain is part of what the core signs. Null without
     * a crypt/key: the core then gives every refund a random reference.
     *
     * @return string|null
     */
    private function referenceKey(): ?string
    {
        $keys = preg_split(
            '/\s+/s',
            trim((string) $this->deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY))
        );
        $first = $keys[0] ?? '';

        return $first === '' ? null : hash_hmac('sha256', self::REFERENCE_KEY_PURPOSE, $first);
    }

    /**
     * A chain without refund services is a wiring mistake, not a configuration state
     *
     * @param string $chain
     * @return never
     */
    private function unknown(string $chain): never
    {
        throw new InvalidArgumentException(sprintf('LedgerDirect has no refund services for chain "%s".', $chain));
    }
}
