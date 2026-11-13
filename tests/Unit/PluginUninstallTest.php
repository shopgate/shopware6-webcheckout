<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Shopgate\WebcheckoutSW6\Entity\OrderDefinition;
use Shopgate\WebcheckoutSW6\SgateWebcheckoutSW6;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\DependencyInjection\ContainerInterface;

class PluginUninstallTest extends TestCase
{
    private Connection $connection;

    private SgateWebcheckoutSW6 $plugin;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([LoginTokenStore::TABLE, OrderDefinition::ENTITY_NAME, 'customer'] as $table) {
            $this->connection->executeStatement('CREATE TABLE `' . $table . '` (`id` INTEGER)');
        }

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(Connection::class)->willReturn($this->connection);

        $this->plugin = new SgateWebcheckoutSW6(true, dirname(__DIR__, 2));
        $this->plugin->setContainer($container);
    }

    public function testUninstallDropsOnlyTheLoginTokenTable(): void
    {
        $this->plugin->uninstall($this->uninstallContext(false));

        self::assertEqualsCanonicalizing(['customer', OrderDefinition::ENTITY_NAME], $this->tables());
    }

    public function testUninstallKeepsTablesWhenUserDataIsKept(): void
    {
        $this->plugin->uninstall($this->uninstallContext(true));

        self::assertEqualsCanonicalizing(
            ['customer', LoginTokenStore::TABLE, OrderDefinition::ENTITY_NAME],
            $this->tables()
        );
    }

    private function uninstallContext(bool $keepUserData): UninstallContext
    {
        $context = $this->createMock(UninstallContext::class);
        $context->method('keepUserData')->willReturn($keepUserData);

        return $context;
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        return $this->connection->createSchemaManager()->listTableNames();
    }
}
