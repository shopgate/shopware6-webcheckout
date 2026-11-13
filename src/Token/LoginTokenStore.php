<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Token;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Keeps the data of issued login tokens on the server. Only a hash of the
 * token id is stored, the id itself is only known to the token holder.
 */
class LoginTokenStore
{
    final public const TABLE = 'sgate_webcheckout_login_token';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    /**
     * @throws Exception
     */
    public function save(
        string $tokenId,
        string $salesChannelId,
        ?string $customerId,
        string $contextToken,
        int $expiresAt,
        int $now
    ): void {
        $this->connection->insert(self::TABLE, [
            'token_hash' => $this->hash($tokenId),
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'customer_id' => $customerId !== null ? Uuid::fromHexToBytes($customerId) : null,
            'context_token' => $contextToken,
            'expires_at' => $this->format($expiresAt),
            'created_at' => $this->format($now),
        ]);
    }

    /**
     * Returns the data of a valid token and removes it, so that every token works only once.
     * The removal decides which request wins if the same token is used in parallel.
     *
     * @throws Exception
     */
    public function consume(string $tokenId, string $salesChannelId, int $now): ?LoginTokenData
    {
        $where = '`token_hash` = :tokenHash AND `sales_channel_id` = :salesChannelId AND `expires_at` > :now';
        $params = [
            'tokenHash' => $this->hash($tokenId),
            'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
            'now' => $this->format($now),
        ];

        $row = $this->connection->fetchAssociative(
            'SELECT `customer_id`, `context_token` FROM `' . self::TABLE . '` WHERE ' . $where,
            $params
        );
        if ($row === false) {
            return null;
        }

        $deleted = $this->connection->executeStatement('DELETE FROM `' . self::TABLE . '` WHERE ' . $where, $params);
        if ($deleted !== 1) {
            return null;
        }

        return new LoginTokenData(
            $row['customer_id'] !== null ? Uuid::fromBytesToHex((string) $row['customer_id']) : null,
            (string) $row['context_token']
        );
    }

    /**
     * @throws Exception
     */
    public function deleteExpired(int $now): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '` WHERE `expires_at` <= :now',
            ['now' => $this->format($now)]
        );
    }

    private function hash(string $tokenId): string
    {
        return hash('sha256', $tokenId);
    }

    private function format(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
