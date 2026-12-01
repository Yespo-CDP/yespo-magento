<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Model\Api\CurlClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class CurlClientTest extends TestCase
{
    private ClientFactory&MockObject $clientFactory;

    /**
     * Requests the mocked Guzzle client received
     *
     * @var list<array{request: RequestInterface, options: array<string, mixed>}>
     */
    private array $history = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->clientFactory = $this->createMock(ClientFactory::class);
    }

    /**
     * @param list<Response|\Throwable> $queue
     * @return CurlClient
     */
    private function makeClient(array $queue): CurlClient
    {
        $mock    = new MockHandler($queue);
        $history = Middleware::history($this->history);
        $this->clientFactory->method('create')->willReturnCallback(
            static function () use ($mock, $history): Client {
                $stack = HandlerStack::create($mock);
                $stack->push($history);
                return new Client(['handler' => $stack]);
            }
        );
        return new CurlClient($this->clientFactory);
    }

    /**
     * @return void
     */
    public function testGetSendsHeadersWithoutBodyAndTheTransportOptions(): void
    {
        $client = $this->makeClient([new Response(200, [], '{"id":1}')]);

        $response = $client->request(
            'GET',
            'https://esputnik.com/api/v1/account/info?x=1',
            ['Accept' => 'application/json', 'Authorization' => 'Basic abc'],
            ['timeout' => 5, 'connect_timeout' => 3]
        );

        $this->assertSame(200, $response->status);
        $this->assertSame('{"id":1}', $response->body);
        $this->assertSame('', $response->error);

        $sent = $this->history[0];
        $this->assertSame('GET', $sent['request']->getMethod());
        $this->assertSame('https://esputnik.com/api/v1/account/info?x=1', (string) $sent['request']->getUri());
        $this->assertSame('Basic abc', $sent['request']->getHeaderLine('Authorization'));
        $this->assertSame('', (string) $sent['request']->getBody());
        $this->assertSame(5, $sent['options'][RequestOptions::TIMEOUT]);
        $this->assertSame(3, $sent['options'][RequestOptions::CONNECT_TIMEOUT]);
        $this->assertTrue($sent['options'][RequestOptions::VERIFY]);
        $this->assertFalse($sent['options'][RequestOptions::HTTP_ERRORS]);
        $this->assertFalse($sent['options'][RequestOptions::ALLOW_REDIRECTS], 'a redirect would turn POST into a body-less GET');
    }

    /**
     * @return void
     */
    public function testPostAndPutSendTheBodyDeleteDoesNot(): void
    {
        $client = $this->makeClient([new Response(200), new Response(200), new Response(200)]);

        $client->request('POST', 'https://esputnik.com/api/v1/contacts', ['Content-Type' => 'application/json'], [], '{"a":1}');
        $client->request('PUT', 'https://esputnik.com/api/v1/contact', [], [], '{"b":2}');
        $client->request('DELETE', 'https://esputnik.com/api/v1/contact?externalCustomerId=5', [], [], '{"ignored":1}');

        $this->assertSame('{"a":1}', (string) $this->history[0]['request']->getBody());
        $this->assertSame('application/json', $this->history[0]['request']->getHeaderLine('Content-Type'));
        $this->assertSame('PUT', $this->history[1]['request']->getMethod());
        $this->assertSame('{"b":2}', (string) $this->history[1]['request']->getBody());
        $this->assertSame('DELETE', $this->history[2]['request']->getMethod());
        $this->assertSame('', (string) $this->history[2]['request']->getBody());
    }

    /**
     * @return void
     */
    public function testHttpErrorStatusIsReturnedWithItsBody(): void
    {
        $client = $this->makeClient([new Response(401, [], '{"error":"unauthorized"}'), new Response(503, [], 'busy')]);

        $unauthorized = $client->request('GET', 'https://esputnik.com/api/v1/account/info');
        $unavailable  = $client->request('POST', 'https://esputnik.com/api/v1/orders', [], [], '{}');

        $this->assertSame([401, '{"error":"unauthorized"}', ''], [$unauthorized->status, $unauthorized->body, $unauthorized->error]);
        $this->assertSame([503, 'busy', ''], [$unavailable->status, $unavailable->body, $unavailable->error]);
    }

    /**
     * @return void
     */
    public function testTransportFailureIsReturnedAsStatusZeroWithTheError(): void
    {
        $client = $this->makeClient([
            new ConnectException('cURL error 7: Failed to connect', new Request('GET', 'https://esputnik.com')),
        ]);

        $response = $client->request('GET', 'https://esputnik.com/api/v1/account/info');

        $this->assertSame(0, $response->status);
        $this->assertSame('', $response->body);
        $this->assertSame('cURL error 7: Failed to connect', $response->error);
        $this->assertTrue($response->isTransportError());
    }

    /**
     * @return void
     */
    public function testAFailureAfterASuccessOnTheSameTransportDoesNotReuseTheEarlierResult(): void
    {
        $client = $this->makeClient([
            new Response(200, [], '{"ok":true}'),
            new ConnectException('Connection refused', new Request('POST', 'https://esputnik.com')),
        ]);
        $this->clientFactory->expects($this->once())->method('create');

        $first  = $client->request('GET', 'https://esputnik.com/api/v1/account/info');
        $second = $client->request('POST', 'https://esputnik.com/api/v1/contact', [], [], '{}');

        $this->assertSame([200, '{"ok":true}', ''], [$first->status, $first->body, $first->error]);
        $this->assertSame([0, '', 'Connection refused'], [$second->status, $second->body, $second->error]);
    }

    /**
     * @return void
     */
    public function testARealRefusedConnectionIsReportedNotThrown(): void
    {
        $this->clientFactory->method('create')->willReturnCallback(static fn (): Client => new Client());
        $client = new CurlClient($this->clientFactory);

        $response = $client->request('GET', 'http://127.0.0.1:1/', [], ['timeout' => 2, 'connect_timeout' => 1]);

        $this->assertSame(0, $response->status);
        $this->assertNotSame('', $response->error);
    }

    /**
     * @return void
     */
    public function testRetryAfterIsReadInSecondsOrAsAnHttpDate(): void
    {
        $client = $this->makeClient([
            new Response(429, ['Retry-After' => '30'], 'slow down'),
            new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 120) . ' GMT']),
            new Response(429),
            new Response(429, ['Retry-After' => 'soon']),
        ]);

        $seconds = $client->request('GET', 'https://esputnik.com/a');
        $date    = $client->request('GET', 'https://esputnik.com/a');
        $absent  = $client->request('GET', 'https://esputnik.com/a');
        $garbage = $client->request('GET', 'https://esputnik.com/a');

        $this->assertSame([429, 'slow down', 30], [$seconds->status, $seconds->body, $seconds->retryAfter]);
        $this->assertGreaterThanOrEqual(110, $date->retryAfter);
        $this->assertLessThanOrEqual(120, $date->retryAfter);
        $this->assertSame(0, $absent->retryAfter);
        $this->assertSame(0, $garbage->retryAfter);
    }

    /**
     * @return void
     */
    public function testEveryResultCarriesTheRequestDuration(): void
    {
        $client = $this->makeClient([
            new Response(200),
            new ConnectException('Connection refused', new Request('GET', 'https://esputnik.com')),
        ]);

        $ok     = $client->request('GET', 'https://esputnik.com/a');
        $failed = $client->request('GET', 'https://esputnik.com/a');

        $this->assertGreaterThanOrEqual(0, $ok->durationMs);
        $this->assertGreaterThanOrEqual(0, $failed->durationMs);
        $this->assertTrue(is_callable($this->history[0]['options'][RequestOptions::ON_STATS] ?? null));
    }
}
