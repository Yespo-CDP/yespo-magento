<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config\Source\CallingCodes;
use Magento\Directory\Model\ResourceModel\Country\Collection as CountryCollection;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Directory\Model\Country;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CallingCodesTest extends TestCase
{
    private CountryCollectionFactory&MockObject $countryCollectionFactory;
    private CallingCodes $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->countryCollectionFactory = $this->createMock(CountryCollectionFactory::class);
        $this->source = new CallingCodes($this->countryCollectionFactory);
    }

    /**
     * @param string $iso2
     * @param string $name
     * @return Country&MockObject
     */
    private function makeCountry(string $iso2, string $name): Country&MockObject
    {
        $country = $this->createMock(Country::class);
        $country->method('getData')->with('country_id')->willReturn($iso2);
        $country->method('getName')->willReturn($name);
        return $country;
    }

    /**
     * @param list<Country&MockObject> $countries
     * @return void
     */
    private function mockCollection(array $countries): void
    {
        $collection = $this->createMock(CountryCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($countries));
        $this->countryCollectionFactory->method('create')->willReturn($collection);
    }

    /**
     * @return void
     */
    public function testToOptionArrayAlwaysIncludesLeadingNoneOption(): void
    {
        $this->mockCollection([]);

        $options = $this->source->toOptionArray();

        $this->assertSame(['value' => '', 'label' => '-- None --'], $options[0]);
    }

    /**
     * @return void
     */
    public function testToOptionArrayIncludesCountryPresentInCallingCodesMap(): void
    {
        $this->mockCollection([$this->makeCountry('UA', 'Ukraine')]);

        $options = $this->source->toOptionArray();

        $this->assertSame([
            ['value' => '', 'label' => '-- None --'],
            ['value' => '380', 'label' => 'Ukraine (+380)'],
        ], $options);
    }

    /**
     * @return void
     */
    public function testToOptionArraySkipsCountryNotInCallingCodesMap(): void
    {
        $this->mockCollection([$this->makeCountry('XX', 'Nowhereland'), $this->makeCountry('UA', 'Ukraine')]);

        $options = $this->source->toOptionArray();

        $this->assertCount(2, $options);
        $this->assertSame('380', $options[1]['value']);
    }

    /**
     * @return void
     */
    public function testToOptionArraySortsCountriesByLabel(): void
    {
        $this->mockCollection([
            $this->makeCountry('UA', 'Ukraine'),
            $this->makeCountry('DE', 'Germany'),
            $this->makeCountry('FR', 'France'),
        ]);

        $options = $this->source->toOptionArray();
        $labels  = array_slice(array_column($options, 'label'), 1);

        $this->assertSame(['France (+33)', 'Germany (+49)', 'Ukraine (+380)'], $labels);
    }

    /**
     * @return void
     */
    public function testToOptionArrayFallsBackToNoneOnlyWhenCollectionFactoryThrows(): void
    {
        $this->countryCollectionFactory->method('create')->willThrowException(new \RuntimeException('directory unavailable'));

        $options = $this->source->toOptionArray();

        $this->assertSame([['value' => '', 'label' => '-- None --']], $options);
    }
}
