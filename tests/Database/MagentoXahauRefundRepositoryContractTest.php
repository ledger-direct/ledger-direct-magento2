<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Database;

/**
 * Every case of MagentoRefundRepositoryContractTest again, on Xahau's refund table.
 */
class MagentoXahauRefundRepositoryContractTest extends MagentoRefundRepositoryContractTest
{
    protected function chain(): string
    {
        return 'XAHAU';
    }
}
