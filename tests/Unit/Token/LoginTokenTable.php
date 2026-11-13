<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Unit\Token;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;

/**
 * In-memory SQLite version of the login token table for unit tests
 */
final class LoginTokenTable
{
    public static function createConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE `' . LoginTokenStore::TABLE . '` (
            `token_hash` CHAR(64) NOT NULL PRIMARY KEY,
            `sales_channel_id` BLOB NOT NULL,
            `customer_id` BLOB NULL,
            `context_token` VARCHAR(255) NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `created_at` DATETIME NOT NULL
        )');

        return $connection;
    }

    /**
     * @phpstan-impure
     */
    public static function count(Connection $connection): int
    {
        return (int) $connection->fetchOne('SELECT COUNT(*) FROM `' . LoginTokenStore::TABLE . '`');
    }
}
