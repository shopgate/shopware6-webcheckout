<?php declare(strict_types=1);

namespace Shopgate\WebcheckoutSW6\Tests\Unit\Services;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopgate\WebcheckoutSW6\Services\CustomerManager;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractLogoutRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Routing\SalesChannelRequestContextResolver;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\CartRestorer;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class CustomerManagerTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7e8f';

    private const CUSTOMER_ID = '0191a5f2a3b47c1e9d2f3a4b5c6d7eaa';

    private CartRestorer&MockObject $cartRestorer;

    /**
     * @var object[]
     */
    private array $dispatched = [];

    /**
     * @var EntityRepository<CustomerCollection>&MockObject
     */
    private EntityRepository&MockObject $customerRepository;

    private SalesChannelContextPersister&MockObject $contextPersister;

    private AbstractSalesChannelContextFactory&MockObject $contextFactory;

    private CustomerManager $manager;

    protected function setUp(): void
    {
        $this->cartRestorer = $this->createMock(CartRestorer::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->dispatched[] = $event;

            return $event;
        });
        $this->customerRepository = $this->createMock(EntityRepository::class);
        $this->contextPersister = $this->createMock(SalesChannelContextPersister::class);
        $this->contextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);

        $this->manager = new CustomerManager(
            $this->cartRestorer,
            $dispatcher,
            $this->customerRepository,
            $this->contextPersister,
            $this->createMock(SalesChannelRequestContextResolver::class),
            $this->createMock(AbstractLogoutRoute::class),
            $this->createMock(Connection::class),
            $this->contextFactory
        );
    }

    /**
     * A customer without stored context gets a restored context without customer,
     * that used to end in a TypeError (HTTP 500) when creating the login event.
     */
    public function testFirstLoginWithoutStoredContextDispatchesLoginEvent(): void
    {
        $customer = $this->customer();
        $storefrontContext = $this->context('storefront-token', null);
        $restoredContext = $this->context('restored-token', null);

        $this->contextPersister->method('load')->willReturn([]);
        $this->contextFactory->method('create')->willReturn($this->context('blank-token', null));
        $this->cartRestorer->expects(self::once())
            ->method('restore')
            ->with(self::CUSTOMER_ID)
            ->willReturn($restoredContext);
        $this->customerRepository->expects(self::once())->method('update');

        $result = $this->manager->loginCustomer($customer, $storefrontContext);

        self::assertSame($restoredContext, $result);
        self::assertCount(1, $this->dispatched);
        $event = $this->dispatched[0];
        self::assertInstanceOf(CustomerLoginEvent::class, $event);
        self::assertSame($customer, $event->getCustomer());
        self::assertSame('restored-token', $event->getContextToken());
    }

    public function testFindLoginCustomerOnlyLoadsActiveCustomersOfTheSalesChannel(): void
    {
        $customer = $this->customer();
        $this->customerRepository->expects(self::once())
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria, Context $context) use ($customer) {
                self::assertSame([self::CUSTOMER_ID], $criteria->getIds());
                $filters = $criteria->getFilters();
                self::assertCount(2, $filters);
                self::assertEquals(new EqualsFilter('active', true), $filters[0]);
                self::assertEquals(new MultiFilter(MultiFilter::CONNECTION_OR, [
                    new EqualsFilter('boundSalesChannelId', null),
                    new EqualsFilter('boundSalesChannelId', self::SALES_CHANNEL_ID),
                ]), $filters[1]);

                return new EntitySearchResult(
                    'customer',
                    1,
                    new CustomerCollection([$customer]),
                    null,
                    $criteria,
                    $context
                );
            });

        self::assertSame($customer, $this->manager->findLoginCustomer(self::CUSTOMER_ID, $this->context('t', null)));
    }

    public function testFindLoginCustomerReturnsNullForUnknownCustomer(): void
    {
        $this->customerRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult(
                'customer',
                0,
                new CustomerCollection(),
                null,
                $criteria,
                $context
            )
        );

        self::assertNull($this->manager->findLoginCustomer(self::CUSTOMER_ID, $this->context('t', null)));
    }

    public function testFindLoginCustomerRefusesInvalidIds(): void
    {
        $this->customerRepository->expects(self::never())->method('search');

        self::assertNull($this->manager->findLoginCustomer('not-a-uuid', $this->context('t', null)));
        self::assertNull($this->manager->findLoginCustomer('', $this->context('t', null)));
    }

    private function customer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(self::CUSTOMER_ID);

        return $customer;
    }

    private function context(string $token, ?CustomerEntity $customer): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')->willReturn($token);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $context->method('getCustomer')->willReturn($customer);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }
}
