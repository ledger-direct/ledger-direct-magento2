<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Database;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Logger\Quiet;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table as DtoFactoriesTable;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;

/**
 * The test database named by LD_TEST_DB_*, through the adapter the shop uses
 */
trait TestDatabase
{
    /** @var array<string, Mysql> by init statement */
    private static array $connections = [];

    /**
     * Magento's MySQL adapter, built as the shop's DI builds it, without an installed shop
     *
     * By default with four-byte UTF-8. `SET NAMES utf8` is what Magento 2.4.7 writes into
     * env.php, and what a shop keeps that still has it there: three-byte UTF-8 only.
     *
     * @param string $initStatements
     * @return Mysql
     */
    private static function connection(string $initStatements = 'SET NAMES utf8mb4'): Mysql
    {
        if (!isset(self::$connections[$initStatements])) {
            $quote = new Quote();
            $renderers = [
                'distinct' => new Select\DistinctRenderer(),
                'columns' => new Select\ColumnsRenderer($quote),
                'union' => new Select\UnionRenderer(),
                'from' => new Select\FromRenderer($quote),
                'where' => new Select\WhereRenderer(),
                'group' => new Select\GroupRenderer($quote),
                'having' => new Select\HavingRenderer(),
                'order' => new Select\OrderRenderer($quote),
                'limitcount' => new Select\LimitRenderer(),
                'forupdate' => new Select\ForUpdateRenderer(),
            ];
            $sort = 0;
            foreach ($renderers as $part => $renderer) {
                $renderers[$part] = ['renderer' => $renderer, 'sort' => $sort += 100, 'part' => $part];
            }

            self::$connections[$initStatements] = new Mysql(
                new StringUtils(),
                new DateTime(),
                new Quiet(),
                new SelectFactory(new Select\SelectRenderer($renderers)),
                [
                    'host' => (string) getenv('LD_TEST_DB_HOST'),
                    'dbname' => (string) getenv('LD_TEST_DB_NAME'),
                    'username' => (string) getenv('LD_TEST_DB_USER'),
                    'password' => (string) getenv('LD_TEST_DB_PASSWORD'),
                    'initStatements' => $initStatements,
                ],
                new Json(),
                // Builds DDL from declarative schema objects, which these tests do not use. A
                // parameter since Magento 2.4.8; an extra argument is ignored on 2.4.7.
                (new \ReflectionClass(DtoFactoriesTable::class))->newInstanceWithoutConstructor()
            );
        }

        return self::$connections[$initStatements];
    }
}
