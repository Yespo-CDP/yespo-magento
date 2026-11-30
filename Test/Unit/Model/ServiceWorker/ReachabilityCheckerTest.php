<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\ServiceWorker;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Api\HttpResponse;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\ServiceWorker\ReachabilityChecker;
use Yespo\Cdp\Model\WebsiteResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ReachabilityCheckerTest extends TestCase
{
    private const SW = 'importScripts("https://cdn.example.com/sw.js");';

    private CurlClientInterface&MockObject $curl;
    private WebsiteResolver&MockObject $websiteResolver;
    private Logger&MockObject $logger;
    private ReachabilityChecker $checker;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->curl            = $this->createMock(CurlClientInterface::class);
        $this->websiteResolver = $this->createMock(WebsiteResolver::class);
        $this->logger          = $this->createMock(Logger::class);
        $config                = $this->createMock(Config::class);
        $config->method('getHttpTimeout')->willReturn(5);
        $config->method('getHttpConnectTimeout')->willReturn(3);

        $this->checker = new ReachabilityChecker($this->curl, $this->websiteResolver, $config, $this->logger);
    }

    /**
     * @return void
     */
    public function testServedContentPasses(): void
    {
        $this->websiteResolver->method('getSecureBaseUrl')->with(1)->willReturn('https://shop.example.com/');
        $this->curl->expects($this->once())->method('request')
            ->with('GET', 'https://shop.example.com/push-yespo-sw-1.js', $this->anything(), ['timeout' => 5, 'connect_timeout' => 3])
            ->willReturn(new HttpResponse(200, self::SW . "\n"));
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame('', $this->checker->check(1, 'push-yespo-sw-1.js', self::SW));
    }

    /**
     * @return array<string, array{HttpResponse, string}>
     */
    public static function failureProvider(): array
    {
        return [
            'not found'        => [new HttpResponse(404, ''), 'answered HTTP 404'],
            'basic auth'       => [new HttpResponse(401, ''), 'answered HTTP 401'],
            'other content'    => [new HttpResponse(200, '<html>404</html>'), 'does not serve the stored service worker'],
            'network error'    => [new HttpResponse(0, '', 'Could not resolve host'), 'is not reachable: Could not resolve host'],
        ];
    }

    /**
     * @dataProvider failureProvider
     * @param HttpResponse $response
     * @param string $reason
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failureProvider')]
    public function testFailuresReturnTheReason(HttpResponse $response, string $reason): void
    {
        $this->websiteResolver->method('getSecureBaseUrl')->willReturn('https://shop.example.com/');
        $this->curl->method('request')->willReturn($response);
        $this->logger->expects($this->once())->method('warning');

        $this->assertStringContainsString($reason, $this->checker->check(1, 'push-yespo-sw-1.js', self::SW));
    }

    /**
     * @return void
     */
    public function testUnresolvedBaseUrlFailsWithoutARequest(): void
    {
        $this->websiteResolver->method('getSecureBaseUrl')->willReturn('');
        $this->curl->expects($this->never())->method('request');

        $this->assertNotSame('', $this->checker->check(1, 'push-yespo-sw-1.js', self::SW));
    }
}
