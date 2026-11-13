<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Unit\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopgate\WebcheckoutSW6\Config;
use Shopgate\WebcheckoutSW6\Services\RedirectValidator;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

class RedirectValidatorTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7e8f';

    private RedirectValidator $validator;

    protected function setUp(): void
    {
        $routes = new RouteCollection();
        foreach (['frontend.account.home.page', 'frontend.checkout.confirm.page', 'store-api.product.search', 'api.action.sync'] as $name) {
            $routes->add($name, new Route('/' . $name));
        }
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        $config = $this->createMock(SystemConfigService::class);
        $config->method('getString')
            ->with(Config::KEY_REDIRECT_HOSTS, self::SALES_CHANNEL_ID)
            ->willReturn("other.example.com,\n Content.Example.com ");

        $this->validator = new RedirectValidator($router, $config);
    }

    #[DataProvider('allowedUrlProvider')]
    public function testAllowsPagesOfTheShop(string $redirectTo): void
    {
        self::assertSame($redirectTo, $this->validator->getAllowedUrl($redirectTo, $this->request(), $this->context()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedUrlProvider(): iterable
    {
        yield 'relative path' => ['/account/address'];
        yield 'relative path with query' => ['/sgwebcheckout/register?foo=bar'];
        yield 'request host' => ['https://shop.test/sgwebcheckout/register'];
        yield 'request host via http' => ['http://shop.test/account'];
        yield 'sales channel domain with path' => ['https://www.shop.test/de/account/profile'];
        yield 'host is case-insensitive' => ['https://WWW.Shop.Test/account'];
        yield 'configured host' => ['https://other.example.com/account/profile'];
        yield 'configured host, trimmed and lowercased' => ['https://content.example.com/'];
    }

    #[DataProvider('refusedUrlProvider')]
    public function testRefusesOtherAddresses(string $redirectTo): void
    {
        self::assertNull($this->validator->getAllowedUrl($redirectTo, $this->request(), $this->context()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrlProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'other host' => ['https://evil.test/account'];
        yield 'shop host as subdomain' => ['https://shop.test.evil.test/'];
        yield 'protocol relative' => ['//evil.test/account'];
        yield 'backslash path' => ['/\\evil.test/account'];
        yield 'tab in path' => ["/\t/evil.test"];
        yield 'newline' => ["/account\nLocation: https://evil.test"];
        yield 'shop host as user info' => ['https://shop.test@evil.test/'];
        yield 'credentials' => ['https://user:pass@shop.test/'];
        yield 'shop host in fragment' => ['https://evil.test#@shop.test'];
        yield 'shop host in query' => ['https://evil.test/?https://shop.test'];
        yield 'backslash host trick' => ['https://evil.test\\@shop.test'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,hello'];
        yield 'other scheme' => ['ftp://shop.test/file'];
        yield 'no scheme' => ['shop.test/account'];
        yield 'route name' => ['frontend.account.home.page'];
    }

    public function testAllowsOnlyExistingStorefrontRoutes(): void
    {
        self::assertTrue($this->validator->isAllowedRoute('frontend.account.home.page'));
        self::assertTrue($this->validator->isAllowedRoute('frontend.checkout.confirm.page'));

        self::assertFalse($this->validator->isAllowedRoute('frontend.does.not.exist'));
        self::assertFalse($this->validator->isAllowedRoute('store-api.product.search'));
        self::assertFalse($this->validator->isAllowedRoute('api.action.sync'));
        self::assertFalse($this->validator->isAllowedRoute(''));
        self::assertFalse($this->validator->isAllowedRoute('https://evil.test'));
    }

    public function testWorksWithoutLoadedDomains(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn(new SalesChannelEntity());
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);

        self::assertNotNull($this->validator->getAllowedUrl('https://shop.test/account', $this->request(), $context));
        self::assertNull($this->validator->getAllowedUrl('https://www.shop.test/account', $this->request(), $context));
    }

    private function request(): Request
    {
        return Request::create('https://shop.test/sgwebcheckout/login?token=x');
    }

    private function context(): SalesChannelContext
    {
        $domains = new SalesChannelDomainCollection();
        foreach (['https://www.shop.test/de', 'https://www.shop.test/en'] as $index => $url) {
            $domain = new SalesChannelDomainEntity();
            $domain->setId('domain' . $index);
            $domain->setUrl($url);
            $domains->add($domain);
        }

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setDomains($domains);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);

        return $context;
    }
}
