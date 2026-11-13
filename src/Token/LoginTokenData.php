<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Token;

/**
 * Server-side data of a login token, never taken from the token itself
 */
final class LoginTokenData
{
    public function __construct(
        public readonly ?string $customerId,
        public readonly string $contextToken
    ) {
    }
}
