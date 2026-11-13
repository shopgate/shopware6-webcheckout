<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Services;

use Shopgate\WebcheckoutSW6\Config;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * Makes sure that the login route only redirects to pages of the shop itself
 */
class RedirectValidator
{
    private const ROUTE_PREFIX = 'frontend.';

    private const SCHEMES = ['http', 'https'];

    public function __construct(
        private readonly RouterInterface $router,
        private readonly SystemConfigService $systemConfig
    ) {
    }

    /**
     * Storefront route names, e.g. frontend.account.home.page
     */
    public function isAllowedRoute(string $route): bool
    {
        return str_starts_with($route, self::ROUTE_PREFIX)
            && $this->router->getRouteCollection()->get($route) !== null;
    }

    /**
     * Returns the URL to redirect to, if it is a relative path or an absolute
     * URL on one of the shop's own hosts, otherwise null
     */
    public function getAllowedUrl(string $redirectTo, Request $request, SalesChannelContext $context): ?string
    {
        // control characters, whitespace and backslashes can turn a path into another host in browsers
        if ($redirectTo === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $redirectTo) === 1) {
            return null;
        }

        if (str_starts_with($redirectTo, '/')) {
            // "//host" is a protocol-relative URL to another host
            return str_starts_with($redirectTo, '//') ? null : $redirectTo;
        }

        $parts = parse_url($redirectTo);
        if (
            !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme']), self::SCHEMES, true)
        ) {
            return null;
        }

        return in_array(strtolower($parts['host']), $this->getAllowedHosts($request, $context), true)
            ? $redirectTo
            : null;
    }

    /**
     * @return string[]
     */
    private function getAllowedHosts(Request $request, SalesChannelContext $context): array
    {
        $hosts = [$request->getHost()];

        foreach ($context->getSalesChannel()->getDomains() ?? [] as $domain) {
            $hosts[] = (string) parse_url($domain->getUrl(), PHP_URL_HOST);
        }

        $configured = $this->systemConfig->getString(Config::KEY_REDIRECT_HOSTS, $context->getSalesChannelId());
        foreach (preg_split('/[\s,]+/', $configured, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $host) {
            $hosts[] = $host;
        }

        return array_values(array_unique(array_filter(array_map('strtolower', $hosts))));
    }
}
