<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit;

use Hardcastle\LedgerDirect\Core\Xrpl\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * etc/db_schema.xml declares what the core's Schema describes for each chain the module
 * carries: the same tables, the same columns under the same names. The CTID lives in tx_ctid
 * on both (core 0.9), the XRPL table carries the migration from before, Xahau's does not.
 *
 * None of these tables may be listed in etc/db_schema_whitelist.json. Magento reads the
 * whitelist of every registered module, but the declared schema of enabled modules only, and
 * drops a table that is listed and not declared: with the tables listed, module:disable and
 * setup:upgrade dropped them with every row, the destination-tag counters included. One key
 * under a table's name is enough for that, so the table must not appear at all.
 */
class DbSchemaTest extends TestCase
{
    private const WHITELIST = '/etc/db_schema_whitelist.json';

    /**
     * @dataProvider chains
     */
    #[DataProvider('chains')]
    public function testTheDeclaredTablesMatchTheCoreSchema(string $chain): void
    {
        $xml = new SimpleXMLElement((string) file_get_contents(dirname(__DIR__, 2) . '/etc/db_schema.xml'));

        foreach (Schema::tables($chain) as $table => $definition) {
            $declared = $xml->xpath('/schema/table[@name="' . $table . '"]');
            $this->assertCount(1, $declared, "$table is declared");
            $columns = [];
            foreach ($declared[0]->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $this->assertSame(array_column($definition['columns'], 'name'), $columns, "$table columns");
            $this->assertArrayNotHasKey($table, $this->whitelist(), "$table must not be whitelisted");
        }
    }

    public function testNoLedgerDirectTableIsWhitelisted(): void
    {
        $listed = array_filter(
            array_keys($this->whitelist()),
            static fn ($table): bool => str_starts_with((string) $table, 'ledger_direct_')
        );

        $this->assertSame([], array_values($listed));
    }

    public static function chains(): iterable
    {
        yield 'XRPL' => ['XRPL'];
        yield 'XAHAU' => ['XAHAU'];
    }

    /**
     * The whitelist as Magento reads it; no file is the same as an empty one
     *
     * @return array<string, mixed>
     */
    private function whitelist(): array
    {
        $path = dirname(__DIR__, 2) . self::WHITELIST;
        if (!file_exists($path)) {
            return [];
        }

        $whitelist = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($whitelist, 'the whitelist is a JSON object');

        return $whitelist;
    }
}
