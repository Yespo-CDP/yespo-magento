<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\CustomerPhoneResolver;
use Yespo\Cdp\Model\Contact\CustomerStoreResolver;
use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Yespo\Cdp\Model\PhoneNormalizer;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Eav\Model\Attribute as EavAttribute;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerMapperTest extends TestCase
{
    private Config&MockObject $config;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private StoreManagerInterface&MockObject $storeManager;
    private EavConfig&MockObject $eavConfig;
    private PhoneNormalizer&MockObject $phoneNormalizer;
    private EventManager&MockObject $eventManager;
    private DateTime&MockObject $dateTime;
    private CustomFieldRegistry&MockObject $customFieldRegistry;
    private CustomerMapper $mapper;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config          = $this->createMock(Config::class);
        $this->scopeConfig     = $this->createMock(ScopeConfigInterface::class);
        $this->storeManager    = $this->createMock(StoreManagerInterface::class);
        $this->eavConfig       = $this->createMock(EavConfig::class);
        $this->phoneNormalizer = $this->createMock(PhoneNormalizer::class);
        $this->eventManager    = $this->createMock(EventManager::class);
        $this->dateTime        = $this->createMock(DateTime::class);
        $this->customFieldRegistry = $this->createMock(CustomFieldRegistry::class);

        $this->mapper = new CustomerMapper(
            $this->config,
            $this->scopeConfig,
            $this->storeManager,
            $this->eavConfig,
            $this->phoneNormalizer,
            $this->eventManager,
            $this->dateTime,
            $this->customFieldRegistry,
            new CustomerPhoneResolver($this->config),
            new ContactNameValidator(),
            $this->storeResolver()
        );
    }

    /**
     * @return CustomerStoreResolver&MockObject
     */
    private function storeResolver(): CustomerStoreResolver&MockObject
    {
        $resolver = $this->createMock(CustomerStoreResolver::class);
        $resolver->method('resolve')->willReturnCallback(
            static fn (Customer $customer): int => (int) $customer->getStoreId()
        );

        return $resolver;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return void
     */
    private function configureConfig(array $overrides = []): void
    {
        $defaults = [
            'isSyncPhoneEnabled'     => false,
            'getPhoneAttributeCode'  => '',
            'isSyncAddressEnabled'   => false,
            'getContactFieldsMapping' => [],
        ];
        foreach (array_merge($defaults, $overrides) as $method => $value) {
            $this->config->method($method)->willReturn($value);
        }
    }

    /**
     * @param string $locale
     * @param string $timezone
     * @return void
     */
    private function configureLocale(string $locale = 'en_US', string $timezone = ''): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => match ($path) {
                'general/locale/code'     => $locale,
                'general/locale/timezone' => $timezone,
                default                   => null,
            }
        );
    }

    /**
     * @param string|null $code
     * @return void
     */
    private function configureWebsite(?string $code): void
    {
        if ($code === null) {
            $this->storeManager->method('getWebsite')->willThrowException(
                new NoSuchEntityException(__('No such website.'))
            );
            return;
        }
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn($code);
        $this->storeManager->method('getWebsite')->willReturn($website);
    }

    /**
     * @param int $id
     * @param array<string, mixed> $data
     * @return Customer&MockObject
     */
    private function makeCustomer(int $id, array $data = []): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDefaultBillingAddress', 'getDefaultShippingAddress'])
            ->getMock();
        $customer->setId($id);
        foreach ($data as $key => $value) {
            $customer->setData($key, $value);
        }
        return $customer;
    }

    /**
     * @param array<string, mixed> $data
     * @return Address&MockObject
     */
    private function makeAddress(array $data): Address&MockObject
    {
        $address = $this->createMock(Address::class);
        $street  = (array) ($data['street'] ?? []);
        $address->method('getStreet')->willReturn($street);
        $address->method('getData')->willReturnCallback(
            static fn (string $key) => $data[$key] ?? ''
        );
        return $address;
    }

    public function testMapBasicFields(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, [
            'firstname' => 'John',
            'lastname'  => 'Doe',
            'email'     => 'john@example.com',
            'website_id' => 1,
        ]);

        $result = $this->mapper->map($customer);

        $this->assertSame('5', $result['externalCustomerId']);
        $this->assertSame('John', $result['firstName']);
        $this->assertSame('Doe', $result['lastName']);
        $this->assertSame('john@example.com', $result['email']);
        $this->assertSame([['type' => 'email', 'value' => 'john@example.com']], $result['channels']);
        $this->assertArrayNotHasKey('phone', $result);
        $this->assertArrayNotHasKey('address', $result);
        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testAttributeCodesToSelectIncludeThePhoneAttributeAndMappedFieldsOfEveryStore(): void
    {
        $website = $this->getMockBuilder(\Magento\Store\Model\Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1 => '1', 2 => '2']);
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $this->config->method('getContactFieldsMapping')->willReturnCallback(
            static fn (?int $storeId): array => $storeId === 1
                ? ['gender' => 5, 'stale_attr' => 9]
                : ['taxvat' => 6, 'gender' => 5]
        );
        $this->eavConfig->method('getAttribute')->willReturnCallback(function (string $entity, string $code) {
            $attribute = $this->createMock(\Magento\Eav\Model\Entity\Attribute\AbstractAttribute::class);
            $attribute->method('getId')->willReturn($code === 'stale_attr' ? null : 10);
            return $attribute;
        });

        $this->assertSame(
            ['firstname', 'lastname', 'email', 'mobile_phone', 'gender', 'taxvat'],
            $this->mapper->getAttributeCodesToSelect(1)
        );
    }

    public function testAttributeCodesToSelectLeaveOutThePhoneAttributeWhenPhoneSyncIsOff(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new NoSuchEntityException(__('No such website.')));
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $this->config->method('getContactFieldsMapping')->willReturn([]);
        $attribute = $this->createMock(\Magento\Eav\Model\Entity\Attribute\AbstractAttribute::class);
        $attribute->method('getId')->willReturn(10);
        $this->eavConfig->method('getAttribute')->willReturn($attribute);

        $this->assertSame(['firstname', 'lastname', 'email'], $this->mapper->getAttributeCodesToSelect(1));
    }

    public function testContactFieldsToUpdateAreTheBaseFieldsWhenPhoneAndAddressSyncAreOff(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new NoSuchEntityException(__('No such website.')));
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);

        $this->assertSame(
            ['externalCustomerId', 'firstName', 'lastName', 'email', 'languageCode', 'timeZone'],
            $this->mapper->getContactFieldsToUpdate(1)
        );
    }

    /**
     * @return void
     */
    public function testContactFieldsToUpdateAddPhoneAndAddressFieldsSyncedOnAnyStoreOfTheWebsite(): void
    {
        $website = $this->getMockBuilder(\Magento\Store\Model\Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1 => '1', 2 => '2', 3 => '3']);
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);
        $this->config->method('isSyncPhoneEnabled')->willReturnCallback(static fn (?int $id): bool => $id !== 1);
        $this->config->method('isSyncAddressEnabled')->willReturnCallback(static fn (?int $id): bool => $id === 1);

        $mapper = new CustomerMapper(
            $this->config,
            $this->scopeConfig,
            $this->storeManager,
            $this->eavConfig,
            $this->phoneNormalizer,
            $this->eventManager,
            $this->dateTime,
            $this->customFieldRegistry,
            new CustomerPhoneResolver($this->config),
            new ContactNameValidator(),
            $this->storeResolver(),
            ['marketId', 'email']
        );

        $fields = $mapper->getContactFieldsToUpdate(1);

        $this->assertSame(
            ['externalCustomerId', 'firstName', 'lastName', 'email', 'languageCode', 'timeZone',
             'address', 'town', 'region', 'postcode', 'countryCode', 'sms', 'marketId'],
            $fields
        );
        $this->assertNotContains('webpush', $fields);
        $this->assertNotContains('mobilepush', $fields);
    }

    public function testMapTruncatesFirstNameAndLastNameTo40Chars(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $longFirst = str_repeat('A', 45);
        $longLast  = str_repeat('B', 45);
        $customer  = $this->makeCustomer(5, ['firstname' => $longFirst, 'lastname' => $longLast]);

        $result = $this->mapper->map($customer);

        $this->assertSame(40, strlen($result['firstName']));
        $this->assertSame(40, strlen($result['lastName']));
        $this->assertSame(str_repeat('A', 40), $result['firstName']);
        $this->assertSame(str_repeat('B', 40), $result['lastName']);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function nameProvider(): array
    {
        return [
            'only digits'                   => ['12345', false],
            'digits and special characters' => ['123-45 (6)', false],
            'only special characters'       => ['---', false],
            'empty'                         => ['', false],
            'letters and a digit'           => ['Anna2', true],
            'one letter among digits'       => ['1a2', true],
            'cyrillic with a digit'         => ['Оля2', true],
        ];
    }

    /**
     * @dataProvider nameProvider
     */
    #[DataProvider('nameProvider')]
    public function testMapLeavesOutANameWithoutALetterAndKeepsTheContact(string $name, bool $sent): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['firstname' => $name, 'lastname' => $name, 'email' => 'jane@example.com']);

        $result = $this->mapper->map($customer);

        $this->assertSame($sent, array_key_exists('firstName', $result));
        $this->assertSame($sent, array_key_exists('lastName', $result));
        if ($sent) {
            $this->assertSame($name, $result['firstName']);
        }
        $this->assertSame('5', $result['externalCustomerId']);
        $this->assertSame('jane@example.com', $result['email']);
        $this->assertContains(['type' => 'email', 'value' => 'jane@example.com'], $result['channels']);
    }

    public function testMapLeavesOutOnlyTheNameThatHasNoLetter(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['firstname' => 'Anna', 'lastname' => '12345']);

        $result = $this->mapper->map($customer);

        $this->assertSame('Anna', $result['firstName']);
        $this->assertArrayNotHasKey('lastName', $result);
    }

    public function testMapKeepsCyrillicNamesUpTo40CharactersIntact(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['firstname' => 'Олександра', 'lastname' => 'Іваненко-Петренківський']);

        $result = $this->mapper->map($customer);

        $this->assertSame('Олександра', $result['firstName']);
        $this->assertSame('Іваненко-Петренківський', $result['lastName']);
        json_encode($result, JSON_THROW_ON_ERROR);
    }

    public function testMapTruncatesLongCyrillicNamesTo40CharactersWithValidUtf8(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, [
            'firstname' => str_repeat('Ї', 45),
            'lastname'  => str_repeat('ж', 41) . 'Є',
        ]);

        $result = $this->mapper->map($customer);

        $this->assertSame(str_repeat('Ї', 40), $result['firstName']);
        $this->assertSame(str_repeat('ж', 40), $result['lastName']);
        $this->assertTrue(mb_check_encoding($result['lastName'], 'UTF-8'));
        json_encode($result, JSON_THROW_ON_ERROR);
    }

    public function testMapSetsPhoneViaAttributeWhenSyncPhoneEnabled(): void
    {
        $this->configureConfig([
            'isSyncPhoneEnabled'    => true,
            'getPhoneAttributeCode' => 'mobile_phone',
        ]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->phoneNormalizer->method('normalize')->with('0501234567')->willReturn('+380501234567');
        $customer = $this->makeCustomer(5, ['mobile_phone' => '0501234567']);

        $result = $this->mapper->map($customer);

        $this->assertSame('+380501234567', $result['phone']);
        $this->assertContains(['type' => 'sms', 'value' => '+380501234567'], $result['channels']);
    }

    public function testMapFallsBackToBillingTelephoneWhenAttributeCodeUnconfigured(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->phoneNormalizer->method('normalize')->with('0679998877')->willReturn('0679998877');
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn($this->makeAddress(['telephone' => '0679998877']));

        $result = $this->mapper->map($customer);

        $this->assertSame('0679998877', $result['phone']);
    }

    public function testMapOmitsPhoneWhenSyncPhoneDisabled(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => false]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['mobile_phone' => '0501234567']);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('phone', $result);
        $this->assertSame([], $result['channels']);
    }

    public function testMapOmitsPhoneWhenResolvedValueEmpty(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn(false);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('phone', $result);
        $this->assertSame([], $result['channels']);
    }

    public function testMapSendsTheEmailInLowerCase(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['email' => ' QA-Buyer.Upper@Example.COM ', 'website_id' => 1]);

        $result = $this->mapper->map($customer);

        $this->assertSame('qa-buyer.upper@example.com', $result['email']);
        $this->assertSame([['type' => 'email', 'value' => 'qa-buyer.upper@example.com']], $result['channels']);
    }

    public function testMapChannelsContainsBothEmailAndSmsWhenBothAvailable(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => true, 'getPhoneAttributeCode' => 'mobile_phone']);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->phoneNormalizer->method('normalize')->willReturnArgument(0);
        $customer = $this->makeCustomer(5, ['email' => 'jane@example.com', 'mobile_phone' => '0671112233']);

        $result = $this->mapper->map($customer);

        $this->assertSame([
            ['type' => 'email', 'value' => 'jane@example.com'],
            ['type' => 'sms', 'value' => '0671112233'],
        ], $result['channels']);
    }

    public function testMapChannelsIsEmptyArrayWhenNoEmailAndPhoneDisabled(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => false]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5, ['email' => '']);

        $result = $this->mapper->map($customer);

        $this->assertSame([], $result['channels']);
    }

    public function testMapSetsAddressWhenSyncAddressEnabledAndBillingPresent(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn($this->makeAddress([
            'street'     => ['123 Main St', 'Apt 4'],
            'city'       => 'Kyiv',
            'region'     => 'Kyiv Oblast',
            'postcode'   => '01001',
            'country_id' => 'UA',
        ]));

        $result = $this->mapper->map($customer);

        $this->assertSame([
            'address'     => '123 Main St, Apt 4',
            'town'        => 'Kyiv',
            'region'      => 'Kyiv Oblast',
            'postcode'    => '01001',
            'countryCode' => 'UA',
        ], $result['address']);
    }

    public function testMapOmitsAddressWhenNoDefaultBillingAddress(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn(false);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('address', $result);
    }

    public function testMapOmitsAddressWhenSyncAddressDisabled(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => false]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('address', $result);
    }

    public function testMapUsesPassedAddressInsteadOfPerCustomerLookupWhenGiven(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->expects($this->never())->method('getDefaultBillingAddress');
        $passedAddress = $this->makeAddress(['street' => ['1 Passed Ave'], 'city' => 'Lviv']);

        $result = $this->mapper->map($customer, $passedAddress);

        $this->assertSame('1 Passed Ave', $result['address']['address']);
        $this->assertSame('Lviv', $result['address']['town']);
    }

    public function testMapUsesPassedAddressForPhoneFallbackWhenGiven(): void
    {
        $this->configureConfig(['isSyncPhoneEnabled' => true, 'getPhoneAttributeCode' => '']);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->phoneNormalizer->method('normalize')->willReturnArgument(0);
        $customer = $this->makeCustomer(5);
        $customer->expects($this->never())->method('getDefaultBillingAddress');
        $passedAddress = $this->makeAddress(['telephone' => '0671112233']);

        $result = $this->mapper->map($customer, $passedAddress);

        $this->assertSame('0671112233', $result['phone']);
    }

    public function testMapFallsBackToTheDefaultShippingAddressWithoutABillingOne(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn(false);
        $customer->method('getDefaultShippingAddress')->willReturn($this->makeAddress([
            'street' => ['5 Shipping Rd'],
            'city'   => 'Odesa',
        ]));

        $result = $this->mapper->map($customer);

        $this->assertSame('5 Shipping Rd', $result['address']['address']);
        $this->assertSame('Odesa', $result['address']['town']);
    }

    public function testMapPrefersTheDefaultBillingAddress(): void
    {
        $this->configureConfig(['isSyncAddressEnabled' => true]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);
        $customer->method('getDefaultBillingAddress')->willReturn($this->makeAddress(['street' => ['1 Billing St'], 'city' => 'Kyiv']));
        $customer->expects($this->never())->method('getDefaultShippingAddress');

        $result = $this->mapper->map($customer);

        $this->assertSame('1 Billing St', $result['address']['address']);
    }

    public function testMapDerivesLanguageCodeFromBareTwoLetterLocale(): void
    {
        $this->configureConfig();
        $this->configureLocale('uk');
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $result = $this->mapper->map($customer);

        $this->assertSame('uk', $result['languageCode']);
    }

    public function testMapLowercasesLanguageCodeFromRegionSuffixedLocale(): void
    {
        $this->configureConfig();
        $this->configureLocale('UK_UA');
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $result = $this->mapper->map($customer);

        $this->assertSame('uk', $result['languageCode']);
    }

    public function testMapFallsBackToEnWhenLocaleEmpty(): void
    {
        $this->configureConfig();
        $this->configureLocale('');
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $result = $this->mapper->map($customer);

        $this->assertSame('en', $result['languageCode']);
    }


    public function testMapDispatchesContactMapAfterEventWithContactAndCustomer(): void
    {
        $this->configureConfig();
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $this->eventManager->expects($this->once())->method('dispatch')->with(
            'yespo_cdp_contact_map_after',
            $this->callback(function (array $args) use ($customer): bool {
                return $args['customer'] === $customer
                    && $args['contact'] instanceof \Magento\Framework\DataObject;
            })
        );

        $this->mapper->map($customer);
    }

    public function testMapOmitsFieldsKeyWhenMappingEmpty(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => []]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $customer = $this->makeCustomer(5);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testMapUsesRawValueWhenAttributeNotFoundInEav(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['custom1' => 101]]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->eavConfig->method('getAttribute')->with('customer', 'custom1')->willReturn(false);
        $customer = $this->makeCustomer(5, ['custom1' => 'Some Value']);

        $result = $this->mapper->map($customer);

        $this->assertSame('Some Value', $result['fields'][0]['value']);
    }

    public function testMapBuildsFieldsAsListOfIdValuePairsNotKeyedByFieldId(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['custom1' => 101, 'custom2' => 202]]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->eavConfig->method('getAttribute')->willReturn(false);
        $customer = $this->makeCustomer(5, ['custom1' => 'First', 'custom2' => 'Second']);

        $result = $this->mapper->map($customer);

        $this->assertSame(
            [
                ['id' => 101, 'value' => 'First'],
                ['id' => 202, 'value' => 'Second'],
            ],
            $result['fields']
        );
    }

    public function testMapFormatsDateOnlyAttributeViaDateTimeFormatDate(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['birthday' => 102]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('datetime');
        $attribute->method('getFrontendInput')->willReturn('date');
        $this->eavConfig->method('getAttribute')->with('customer', 'birthday')->willReturn($attribute);
        $this->dateTime->expects($this->once())->method('formatDate')->willReturn('2020-01-15');

        $customer = $this->makeCustomer(5, ['birthday' => '2020-01-15 00:00:00']);

        $result = $this->mapper->map($customer);

        $this->assertSame('2020-01-15', $result['fields'][0]['value']);
    }

    public function testMapFormatsFullDatetimeAttributeAsIsoString(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['last_login' => 103]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('datetime');
        $attribute->method('getFrontendInput')->willReturn('datetime');
        $this->eavConfig->method('getAttribute')->with('customer', 'last_login')->willReturn($attribute);
        $this->dateTime->expects($this->never())->method('formatDate');

        $customer = $this->makeCustomer(5, ['last_login' => '2020-01-15 10:30:00']);

        $result = $this->mapper->map($customer);

        $value = (string) $result['fields'][0]['value'];
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value);
    }

    public function testMapSkipsFieldWhenDatetimeValueIsInvalid(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['birthday' => 102]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('datetime');
        $this->eavConfig->method('getAttribute')->with('customer', 'birthday')->willReturn($attribute);

        $customer = $this->makeCustomer(5, ['birthday' => 'not-a-date']);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testMapResolvesSelectAttributeViaOptionText(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['gender' => 104]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $source = $this->createMock(AbstractSource::class);
        $source->method('getOptionText')->with('1')->willReturn('Male');
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('int');
        $attribute->method('getFrontendInput')->willReturn('select');
        $attribute->method('getSource')->willReturn($source);
        $this->eavConfig->method('getAttribute')->with('customer', 'gender')->willReturn($attribute);

        $customer = $this->makeCustomer(5, ['gender' => '1']);

        $result = $this->mapper->map($customer);

        $this->assertSame('Male', $result['fields'][0]['value']);
    }

    public function testMapSkipsSelectAttributeWhenOptionTextUnresolved(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['gender' => 104]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $source = $this->createMock(AbstractSource::class);
        $source->method('getOptionText')->willReturn('');
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('int');
        $attribute->method('getFrontendInput')->willReturn('select');
        $attribute->method('getSource')->willReturn($source);
        $this->eavConfig->method('getAttribute')->with('customer', 'gender')->willReturn($attribute);

        $customer = $this->makeCustomer(5, ['gender' => '99']);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testMapFallsBackToRawValueWhenSourceLookupThrows(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['nickname' => 105]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('varchar');
        $attribute->method('getSource')->willThrowException(new \RuntimeException('no source model'));
        $this->eavConfig->method('getAttribute')->with('customer', 'nickname')->willReturn($attribute);

        $customer = $this->makeCustomer(5, ['nickname' => 'Johnny']);

        $result = $this->mapper->map($customer);

        $this->assertSame('Johnny', $result['fields'][0]['value']);
    }

    public function testMapImplodesArrayValueWhenAttributeNotFoundInEav(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['interests' => 106]]);
        $this->configureLocale();
        $this->configureWebsite(null);
        $this->eavConfig->method('getAttribute')->with('customer', 'interests')->willReturn(false);

        $customer = $this->makeCustomer(5, ['interests' => ['Sports', '', 'Music']]);

        $result = $this->mapper->map($customer);

        $this->assertSame('Sports, Music', $result['fields'][0]['value']);
    }

    public function testMapJoinsLabelsOfSeveralMultiselectValues(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['interests' => 106]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $source = $this->createMock(AbstractSource::class);
        $source->method('getOptionText')->with('1,2')->willReturn(['Sports', 'Music']);
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('varchar');
        $attribute->method('getFrontendInput')->willReturn('multiselect');
        $attribute->method('getSource')->willReturn($source);
        $this->eavConfig->method('getAttribute')->with('customer', 'interests')->willReturn($attribute);

        $result = $this->mapper->map($this->makeCustomer(5, ['interests' => '1,2']));

        $this->assertSame([['id' => 106, 'value' => 'Sports, Music']], $result['fields']);
    }

    public function testMapSkipsMultiselectFieldWhenOptionTextUnresolved(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['interests' => 106]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $source = $this->createMock(AbstractSource::class);
        $source->method('getOptionText')->willReturn([]);
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('varchar');
        $attribute->method('getFrontendInput')->willReturn('multiselect');
        $attribute->method('getSource')->willReturn($source);
        $this->eavConfig->method('getAttribute')->with('customer', 'interests')->willReturn($attribute);

        $customer = $this->makeCustomer(5, ['interests' => '1,2']);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testMapSkipsFieldWhenResolvedValueIsEmptyString(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['custom1' => 101]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $customer = $this->makeCustomer(5, ['custom1' => '']);

        $result = $this->mapper->map($customer);

        $this->assertArrayNotHasKey('fields', $result);
    }

    public function testMapUsesDateOnlyFormatWhenRegistryReportsDateTypeEvenForDatetimeFrontendInput(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['last_login' => 103]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('datetime');
        $attribute->method('getFrontendInput')->willReturn('datetime');
        $this->eavConfig->method('getAttribute')->with('customer', 'last_login')->willReturn($attribute);
        $this->customFieldRegistry->method('getType')->with(103)->willReturn('date');
        $this->dateTime->expects($this->once())->method('formatDate')->willReturn('2020-01-15');

        $customer = $this->makeCustomer(5, ['last_login' => '2020-01-15 10:30:00']);

        $result = $this->mapper->map($customer);

        $this->assertSame('2020-01-15', $result['fields'][0]['value']);
    }

    public function testMapUsesFullIsoDatetimeWhenRegistryReportsNonDateType(): void
    {
        $this->configureConfig(['getContactFieldsMapping' => ['birthday' => 102]]);
        $this->configureLocale();
        $this->configureWebsite(null);

        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn('datetime');
        $attribute->method('getFrontendInput')->willReturn('date');
        $this->eavConfig->method('getAttribute')->with('customer', 'birthday')->willReturn($attribute);
        $this->customFieldRegistry->method('getType')->with(102)->willReturn('datetime');
        $this->dateTime->expects($this->never())->method('formatDate');

        $customer = $this->makeCustomer(5, ['birthday' => '2020-01-15 10:30:00']);

        $result = $this->mapper->map($customer);

        $value = (string) $result['fields'][0]['value'];
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value);
    }
}
