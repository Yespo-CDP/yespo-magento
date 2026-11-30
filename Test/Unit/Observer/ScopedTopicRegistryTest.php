<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;

class ScopedTopicRegistryTest extends TestCase
{
    /**
     * @var string[]
     */
    private const SCOPED_TOPICS = [
        'yespo.contact.sync',
        'yespo.contact.delete',
    ];

    private const SCOPE_KEY = 'storeId';

    /**
     * @return void
     */
    public function testEveryObserverPublishingAScopedTopicSetsTheScopeKeySomewhereInTheClass(): void
    {
        $moduleDir   = dirname(__DIR__, 3);
        $observerDir = $moduleDir . '/Observer';
        $files       = glob($observerDir . '/*.php') ?: [];
        self::assertNotEmpty($files, "No Observer files found under $observerDir - check the path.");
        $files[] = $moduleDir . '/Model/Queue/RealtimeSyncDispatcher.php';

        $matchedAnyFile = false;

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            if (!str_contains($source, 'publish(')) {
                continue;
            }

            foreach (self::SCOPED_TOPICS as $topic) {
                if (!str_contains($source, "'" . $topic . "'")) {
                    continue;
                }
                $matchedAnyFile = true;

                self::assertStringContainsString(
                    "'" . self::SCOPE_KEY . "'",
                    $source,
                    basename($file) . " references topic '$topic' but never sets '" . self::SCOPE_KEY
                        . "' anywhere in the class. A future multi-Website consumer resolves the "
                        . "Yespo api_key/base_url from that key - without it, every message from this "
                        . "Observer would silently fall back to the default/current scope instead of "
                        . "the actual customer's own Website (this exact bug shipped upstream in "
                        . 'CustomerRegisterObserver/CustomerUpdateObserver/SubscriptionPreference on '
                        . '2026-07-20, see yespo/cdp/multisite). Add the scope key to the published '
                        . 'payload.'
                );
            }
        }

        self::assertTrue(
            $matchedAnyFile,
            'No Observer file matched any known scoped topic in SCOPED_TOPICS - the topic list is '
                . 'stale, or the Observer directory moved.'
        );
    }
}
