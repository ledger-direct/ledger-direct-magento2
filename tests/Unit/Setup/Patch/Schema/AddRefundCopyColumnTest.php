<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Setup\Patch\Schema;

use Hardcastle\LedgerDirect\Setup\Patch\Schema\AddRefundCopyColumn;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The column for the copy of an order's refunds (LD-0053, plan D9) against a stubbed adapter;
 * what setup:upgrade and module:disable do to it was probed in a throwaway shop
 */
class AddRefundCopyColumnTest extends TestCase
{
    /** @var AdapterInterface|MockObject */
    private $connection;

    private AddRefundCopyColumn $patch;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $schemaSetup = $this->createStub(SchemaSetupInterface::class);
        $schemaSetup->method('getConnection')->willReturn($this->connection);
        $schemaSetup->method('getTable')->willReturnCallback(fn (string $table) => 'pfx_' . $table);
        $this->patch = new AddRefundCopyColumn($schemaSetup);
    }

    public function testAddsANullableTextColumnToTheOrderPayment(): void
    {
        $this->connection->method('tableColumnExists')->with('pfx_sales_order_payment', 'ledger_direct_refunds')->willReturn(false);
        $this->connection->expects($this->once())->method('addColumn')->with(
            'pfx_sales_order_payment',
            'ledger_direct_refunds',
            $this->callback(static fn (array $definition): bool => $definition['type'] === 'text' && $definition['nullable'] === true)
        );

        $this->patch->apply();
    }

    public function testLeavesAColumnThatIsThere(): void
    {
        $this->connection->method('tableColumnExists')->willReturn(true);
        $this->connection->expects($this->never())->method('addColumn');

        $this->patch->apply();
    }

    /**
     * Declared and whitelisted, the column would be dropped while the module is disabled
     */
    public function testTheColumnIsNeitherDeclaredNorWhitelistedNorReverted(): void
    {
        $root = dirname(__DIR__, 5);
        $xml = new SimpleXMLElement((string) file_get_contents($root . '/etc/db_schema.xml'));
        $whitelist = is_file($root . '/etc/db_schema_whitelist.json')
            ? (string) file_get_contents($root . '/etc/db_schema_whitelist.json')
            : '';

        $this->assertSame([], $xml->xpath('//column[@name="ledger_direct_refunds"]'));
        $this->assertStringNotContainsString('ledger_direct_refunds', $whitelist);
        $this->assertNotInstanceOf(PatchRevertableInterface::class, $this->patch);
    }
}
