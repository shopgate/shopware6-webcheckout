<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Services;

use Doctrine\DBAL\Exception as DBALException;
use ReallySimpleJWT\Exception\BuildException;
use ReallySimpleJWT\Exception\EncodeException;
use ReallySimpleJWT\Exception\JwtException;
use ReallySimpleJWT\Exception\ParsedException;
use Shopgate\WebcheckoutSW6\Token\LoginTokenData;
use Shopgate\WebcheckoutSW6\Token\LoginTokenStore;
use Shopgate\WebcheckoutSW6\Token\TokenBuilder;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Login tokens are signed JWTs that carry nothing but a random id. Everything
 * needed to sign in is kept server-side in the LoginTokenStore.
 */
class TokenManager
{
    private const LIFETIME_SECONDS = 60;

    private const ALGORITHM = 'HS256';

    private const CLAIM_TOKEN_ID = 'jti';

    public function __construct(
        private readonly TokenBuilder $tokens,
        private readonly LoginTokenStore $store,
        private readonly string $secret
    ) {
    }

    /**
     * @return array{token: string, expiration: int}
     * @throws BuildException|EncodeException|DBALException
     */
    public function createToken(SalesChannelContext $context, string $domain): array
    {
        $now = time();
        $expiration = $now + self::LIFETIME_SECONDS;
        $tokenId = bin2hex(random_bytes(32));

        $this->store->deleteExpired($now);
        $this->store->save(
            $tokenId,
            $context->getSalesChannelId(),
            $context->getCustomer()?->getId(),
            $context->getToken(),
            $expiration,
            $now
        );

        return [
            'token' => $this->tokens->createCustomPayload($this->secret, $expiration, $domain, [
                self::CLAIM_TOKEN_ID => $tokenId,
            ])->getToken(),
            'expiration' => $expiration,
        ];
    }

    /**
     * Returns the login data of a token issued by us for this sales channel and invalidates
     * the token. Returns null for forged, expired, foreign or already used tokens.
     *
     * @throws DBALException
     */
    public function consumeToken(string $jwt, string $salesChannelId): ?LoginTokenData
    {
        $tokenId = $this->getVerifiedTokenId($jwt);

        return $tokenId === null ? null : $this->store->consume($tokenId, $salesChannelId, time());
    }

    private function getVerifiedTokenId(string $jwt): ?string
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $parsed = $this->tokens->parser($jwt)->parse();
        } catch (JwtException|ParsedException) {
            return null;
        }

        // only our own algorithm, this also rules out "none"
        if (($parsed->getHeader()['alg'] ?? null) !== self::ALGORITHM) {
            return null;
        }

        if (!$this->tokens->validate($jwt, $this->secret) || !$this->tokens->validateExpiration($jwt)) {
            return null;
        }

        $tokenId = $parsed->getPayload()[self::CLAIM_TOKEN_ID] ?? null;

        return is_string($tokenId) && preg_match('/^[0-9a-f]{64}$/', $tokenId) === 1 ? $tokenId : null;
    }
}
