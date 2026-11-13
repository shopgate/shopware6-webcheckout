<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\System\Db\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Stores the login tokens handed out to the App, so that each token
 * can only be used once and its data never leaves the server.
 */
class Migration1794491109CreateLoginTokenTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1794491109;
    }

    /**
     * @throws Exception
     */
    public function update(Connection $connection): void
    {
        $table = LoginTokenStore::TABLE;
        $sql = <<<SQL
        CREATE TABLE IF NOT EXISTS `{$table}` (
          `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the token id',
          `sales_channel_id` BINARY(16) NOT NULL COMMENT 'Sales channel the token was issued for',
          `customer_id` BINARY(16) NULL COMMENT 'Customer to sign in, NULL for guests',
          `context_token` VARCHAR(255) NOT NULL COMMENT 'Store API context token of the App session',
          `expires_at` DATETIME(3) NOT NULL,
          `created_at` DATETIME(3) NOT NULL,
          PRIMARY KEY (`token_hash`),
          KEY `idx.sgate_webcheckout_login_token.expires_at` (`expires_at`),
          CONSTRAINT `fk.sgate_webcheckout_login_token.sales_channel_id` FOREIGN KEY (`sales_channel_id`)
            REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk.sgate_webcheckout_login_token.customer_id` FOREIGN KEY (`customer_id`)
            REFERENCES `customer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Shopgate WebCheckout login tokens' COLLATE=utf8mb4_unicode_ci;
SQL;
        $connection->executeStatement($sql);
    }

    public function updateDestructive(Connection $connection): void
    {
        // none
    }
}
