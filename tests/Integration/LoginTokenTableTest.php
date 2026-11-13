<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Shopgate\WebcheckoutSW6\System\Db\Migration\Migration1794491109CreateLoginTokenTable;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Runs the migration and the token store against MySQL, e.g.
 * SGATE_TEST_DATABASE_URL=mysql://root:root@127.0.0.1:3306/sgate_test
 * Uses stub `sales_channel` / `customer` tables when they do not exist, so never point it at a shop database.
 */
class LoginTokenTableTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7e8f';

    private const CUSTOMER_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7eaa';

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('SGATE_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('SGATE_TEST_DATABASE_URL is not set');
        }

        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
        $this->connection = DriverManager::getConnection($params);
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . LoginTokenStore::TABLE . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `customer`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `sales_channel`');
        $this->connection->executeStatement('CREATE TABLE `sales_channel` (`id` BINARY(16) NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $this->connection->executeStatement('CREATE TABLE `customer` (`id` BINARY(16) NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $this->connection->insert('sales_channel', ['id' => Uuid::fromHexToBytes(self::SALES_CHANNEL_ID)]);
        $this->connection->insert('customer', ['id' => Uuid::fromHexToBytes(self::CUSTOMER_ID)]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->connection)) {
            return;
        }
        foreach ([LoginTokenStore::TABLE, 'customer', 'sales_channel'] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }

    public function testMigrationIsRepeatableAndStoreWorksOnMysql(): void
    {
        $migration = new Migration1794491109CreateLoginTokenTable();
        $migration->update($this->connection);
        $migration->update($this->connection);
        $migration->updateDestructive($this->connection);

        $store = new LoginTokenStore($this->connection);
        $now = time();
        $customerToken = bin2hex(random_bytes(32));
        $guestToken = bin2hex(random_bytes(32));
        $expiredToken = bin2hex(random_bytes(32));
        $store->save($customerToken, self::SALES_CHANNEL_ID, self::CUSTOMER_ID, 'context-a', $now + 60, $now);
        $store->save($guestToken, self::SALES_CHANNEL_ID, null, 'context-b', $now + 60, $now);
        $store->save($expiredToken, self::SALES_CHANNEL_ID, null, 'context-c', $now - 1, $now - 61);

        $customer = $store->consume($customerToken, self::SALES_CHANNEL_ID, $now);
        self::assertNotNull($customer);
        self::assertSame(self::CUSTOMER_ID, $customer->customerId);
        self::assertSame('context-a', $customer->contextToken);
        self::assertNull($store->consume($customerToken, self::SALES_CHANNEL_ID, $now));
        self::assertNull($store->consume($expiredToken, self::SALES_CHANNEL_ID, $now));

        $store->deleteExpired($now);
        self::assertSame(1, $this->countTokens());

        $guest = $store->consume($guestToken, self::SALES_CHANNEL_ID, $now);
        self::assertNotNull($guest);
        self::assertNull($guest->customerId);
        self::assertSame(0, $this->countTokens());
    }

    public function testTokensAreRemovedWithTheirCustomerOrSalesChannel(): void
    {
        (new Migration1794491109CreateLoginTokenTable())->update($this->connection);
        $store = new LoginTokenStore($this->connection);
        $now = time();
        $store->save(bin2hex(random_bytes(32)), self::SALES_CHANNEL_ID, self::CUSTOMER_ID, 'a', $now + 60, $now);
        $store->save(bin2hex(random_bytes(32)), self::SALES_CHANNEL_ID, null, 'b', $now + 60, $now);

        $this->connection->delete('customer', ['id' => Uuid::fromHexToBytes(self::CUSTOMER_ID)]);
        self::assertSame(1, $this->countTokens());

        $this->connection->delete('sales_channel', ['id' => Uuid::fromHexToBytes(self::SALES_CHANNEL_ID)]);
        self::assertSame(0, $this->countTokens());
    }

    private function countTokens(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . LoginTokenStore::TABLE . '`');
    }
}
