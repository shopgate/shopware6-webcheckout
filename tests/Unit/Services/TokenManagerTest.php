<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Unit\Services;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReallySimpleJWT\Encoders\EncodeHS256;
use Shopgate\WebcheckoutSW6\Services\TokenManager;
use Shopgate\WebcheckoutSW6\Tests\Unit\Token\LoginTokenTable;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;
use Shopgate\WebcheckoutSW6\Token\TokenBuilder;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class TokenManagerTest extends TestCase
{
    private const SECRET = 'Test-Secret-For-Signing-1234';

    private const SALES_CHANNEL_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7e8f';

    private const OTHER_SALES_CHANNEL_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7e90';

    private const CUSTOMER_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7eaa';

    private const CONTEXT_TOKEN = 'AppContextToken0123456789abcdef';

    private Connection $connection;

    private LoginTokenStore $store;

    private TokenManager $manager;

    protected function setUp(): void
    {
        $this->connection = LoginTokenTable::createConnection();
        $this->store = new LoginTokenStore($this->connection);
        $this->manager = new TokenManager(new TokenBuilder(), $this->store, self::SECRET);
    }

    public function testCustomerTokenSignsInExactlyOnce(): void
    {
        $issued = $this->manager->createToken($this->context(self::CUSTOMER_ID), 'shop.test');

        self::assertEqualsWithDelta(time() + 60, $issued['expiration'], 2);

        $data = $this->manager->consumeToken($issued['token'], self::SALES_CHANNEL_ID);
        self::assertNotNull($data);
        self::assertSame(self::CUSTOMER_ID, $data->customerId);
        self::assertSame(self::CONTEXT_TOKEN, $data->contextToken);

        self::assertNull($this->manager->consumeToken($issued['token'], self::SALES_CHANNEL_ID));
        self::assertSame(0, LoginTokenTable::count($this->connection));
    }

    public function testGuestTokenCarriesContextTokenServerSide(): void
    {
        $issued = $this->manager->createToken($this->context(null), 'shop.test');

        $data = $this->manager->consumeToken($issued['token'], self::SALES_CHANNEL_ID);
        self::assertNotNull($data);
        self::assertNull($data->customerId);
        self::assertSame(self::CONTEXT_TOKEN, $data->contextToken);
    }

    public function testTokenDoesNotContainCustomerOrContextToken(): void
    {
        $issued = $this->manager->createToken($this->context(self::CUSTOMER_ID), 'shop.test');

        $payload = $this->decodePart($issued['token'], 1);
        self::assertEqualsCanonicalizing(['iss', 'exp', 'iat', 'jti'], array_keys($payload));
        self::assertStringNotContainsString(self::CONTEXT_TOKEN, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::CUSTOMER_ID, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(['alg' => 'HS256', 'typ' => 'JWT'], $this->decodePart($issued['token'], 0));
    }

    public function testRefusesTokenOfOtherSalesChannelWithoutUsingIt(): void
    {
        $issued = $this->manager->createToken($this->context(self::CUSTOMER_ID), 'shop.test');

        self::assertNull($this->manager->consumeToken($issued['token'], self::OTHER_SALES_CHANNEL_ID));
        self::assertNotNull($this->manager->consumeToken($issued['token'], self::SALES_CHANNEL_ID));
    }

    public function testRefusesUnsignedTokens(): void
    {
        $issued = $this->manager->createToken($this->context(self::CUSTOMER_ID), 'shop.test');
        $payload = explode('.', $issued['token'])[1];

        foreach (['none', 'None', 'NONE'] as $alg) {
            $header = $this->encode(['alg' => $alg, 'typ' => 'JWT']);
            self::assertNull($this->manager->consumeToken($header . '.' . $payload . '.', self::SALES_CHANNEL_ID));
            self::assertNull($this->manager->consumeToken($header . '.' . $payload . '.x', self::SALES_CHANNEL_ID));
        }

        $header = $this->encode(['alg' => 'HS512', 'typ' => 'JWT']);
        $signature = explode('.', $issued['token'])[2];
        self::assertNull($this->manager->consumeToken($header . '.' . $payload . '.' . $signature, self::SALES_CHANNEL_ID));

        // still usable by its real holder
        self::assertNotNull($this->manager->consumeToken($issued['token'], self::SALES_CHANNEL_ID));
    }

    public function testRefusesTokenSignedWithAnotherSecret(): void
    {
        $tokenId = $this->storeTokenId();
        $forged = (new TokenBuilder())
            ->createCustomPayload('Another-Secret-1234567', time() + 60, 'shop.test', ['jti' => $tokenId])
            ->getToken();

        self::assertNull($this->manager->consumeToken($forged, self::SALES_CHANNEL_ID));
    }

    public function testHolderCannotExtendTheTokenLifetime(): void
    {
        $issued = $this->manager->createToken($this->context(self::CUSTOMER_ID), 'shop.test');
        [$header, , $signature] = explode('.', $issued['token']);
        $payload = $this->decodePart($issued['token'], 1);
        $payload['exp'] += 3600;

        $edited = $header . '.' . $this->encode($payload) . '.' . $signature;
        self::assertNull($this->manager->consumeToken($edited, self::SALES_CHANNEL_ID));
    }

    public function testRefusesExpiredToken(): void
    {
        $tokenId = $this->storeTokenId();
        // the builder refuses past expiration dates, so sign it by hand
        $expired = $this->sign(['iss' => 'shop.test', 'iat' => time() - 61, 'exp' => time() - 1, 'jti' => $tokenId]);

        self::assertNull($this->manager->consumeToken($expired, self::SALES_CHANNEL_ID));
    }

    public function testServerSideExpiryWins(): void
    {
        $tokenId = $this->storeTokenId(time() - 1);
        $token = (new TokenBuilder())
            ->createCustomPayload(self::SECRET, time() + 3600, 'shop.test', ['jti' => $tokenId])
            ->getToken();

        self::assertNull($this->manager->consumeToken($token, self::SALES_CHANNEL_ID));
    }

    public function testRefusesTokensOfThePreviousFormat(): void
    {
        $legacy = (new TokenBuilder())->createCustomPayload(self::SECRET, time() + 60, 'shop.test', [
            'user-id' => self::CUSTOMER_ID,
            'sw-context-token' => self::CONTEXT_TOKEN,
        ])->getToken();

        self::assertNull($this->manager->consumeToken($legacy, self::SALES_CHANNEL_ID));
    }

    public function testRefusesUnknownOrMalformedTokenIds(): void
    {
        foreach ([bin2hex(random_bytes(32)), 'abc', str_repeat('G', 64), 123] as $tokenId) {
            $token = (new TokenBuilder())
                ->createCustomPayload(self::SECRET, time() + 60, 'shop.test', ['jti' => $tokenId])
                ->getToken();
            self::assertNull($this->manager->consumeToken($token, self::SALES_CHANNEL_ID));
        }
    }

    #[DataProvider('garbageProvider')]
    public function testRefusesGarbage(string $token): void
    {
        $this->storeTokenId();

        self::assertNull($this->manager->consumeToken($token, self::SALES_CHANNEL_ID));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function garbageProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'no structure' => ['not-a-token'];
        yield 'empty parts' => ['..'];
        yield 'not base64 json' => ['a.b.c'];
        yield 'json scalar header' => [rtrim(strtr(base64_encode('"x"'), '+/', '-_'), '=') . '.e30.c2ln'];
    }

    public function testCreatingTokensRemovesExpiredOnes(): void
    {
        $expiredHash = hash('sha256', $this->storeTokenId(time() - 10));
        $validHash = hash('sha256', $this->storeTokenId());

        $this->manager->createToken($this->context(null), 'shop.test');

        $hashes = $this->connection->fetchFirstColumn('SELECT `token_hash` FROM `' . LoginTokenStore::TABLE . '`');
        self::assertCount(2, $hashes);
        self::assertContains($validHash, $hashes);
        self::assertNotContains($expiredHash, $hashes);
    }

    private function storeTokenId(?int $expiresAt = null): string
    {
        $tokenId = bin2hex(random_bytes(32));
        $this->store->save(
            $tokenId,
            self::SALES_CHANNEL_ID,
            self::CUSTOMER_ID,
            self::CONTEXT_TOKEN,
            $expiresAt ?? time() + 60,
            time()
        );

        return $tokenId;
    }

    private function context(?string $customerId): SalesChannelContext
    {
        $customer = null;
        if ($customerId !== null) {
            $customer = new CustomerEntity();
            $customer->setId($customerId);
        }

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $context->method('getToken')->willReturn(self::CONTEXT_TOKEN);
        $context->method('getCustomer')->willReturn($customer);

        return $context;
    }

    private function sign(array $payload): string
    {
        $encoder = new EncodeHS256(self::SECRET);
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];

        return $encoder->encode($header) . '.' . $encoder->encode($payload) . '.' . $encoder->signature($header, $payload);
    }

    private function decodePart(string $token, int $index): array
    {
        $part = explode('.', $token)[$index];

        return json_decode(base64_decode(strtr($part, '-_', '+/'), true) ?: '', true, 512, JSON_THROW_ON_ERROR);
    }

    private function encode(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
