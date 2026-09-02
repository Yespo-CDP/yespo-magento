<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

use Magento\Framework\HTTP\Client\Curl as BaseCurl;

/**
 * Class CurlClient
 * @package Yespo\Cdp\Model\Api
 */
class CurlClient extends BaseCurl implements CurlClientInterface
{
    /**
     * @param string $method
     * @param string $uri
     * @param array<string, string> $headers
     * @param array<int, mixed> $options
     * @param string $body
     * @return void
     */
    public function request(
        string $method,
        string $uri,
        array $headers = [],
        array $options = [],
        string $body = ''
    ): void {
        $this->setHeaders($headers);

        $curlOptions = $options + [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => true,
        ];
        if ($method === 'PUT') {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        }
        $this->setOptions($curlOptions);

        try {
            switch ($method) {
                case 'POST':
                    $this->post($uri, $body);
                    break;
                case 'PUT':
                    $this->makeRequest('PUT', $uri);
                    break;
                case 'DELETE':
                    $this->makeRequest('DELETE', $uri);
                    break;
                default:
                    $this->get($uri);
            }
        } catch (\Exception) {

        }
    }

    /**
     * @return string
     */
    public function getBody(): string
    {
        return (string) parent::getBody();
    }

    /**
     * @return int
     */
    public function getStatus(): int
    {
        return (int) parent::getStatus();
    }
}
