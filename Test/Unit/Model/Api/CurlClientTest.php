<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Model\Api\CurlClient;
use PHPUnit\Framework\TestCase;

/**
 * Class CurlClientTest
 * @package Yespo\Cdp\Test\Unit\Model\Api
 */
class CurlClientTest extends TestCase
{
    private CurlClient $client;

    protected function setUp(): void
    {
        $this->client = new CurlClient();
    }

    public function testInitialBodyIsEmpty(): void
    {
        $this->assertSame('', $this->client->getBody());
    }

    public function testInitialStatusIsZero(): void
    {
        $this->assertSame(0, $this->client->getStatus());
    }

    public function testGetBodyReturnsStringAfterRequest(): void
    {
        $this->client->request('GET', 'https://httpbin.org/get');
        $this->assertIsString($this->client->getBody());
    }

    public function testGetStatusReturnsIntAfterRequest(): void
    {
        $this->client->request('GET', 'https://httpbin.org/get');
        $this->assertIsInt($this->client->getStatus());
    }

    public function testStatusIsZeroForInvalidUrl(): void
    {
        $this->client->request('GET', 'https://invalid.esputnik.internal/nonexistent', [], [
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
        ]);
        $this->assertSame(0, $this->client->getStatus());
        $this->assertSame('', $this->client->getBody());
    }
}
