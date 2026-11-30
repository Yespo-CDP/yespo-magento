<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Model\Config\SystemOptionsResetter;

class SystemOptionsResetterTest extends TestCase
{
    public function testDeletesEveryListedPathAtDefaultScopeAndCleansConfigCache(): void
    {
        $deleted = [];
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('delete')->willReturnCallback(
            function (string $path, string $scope) use (&$deleted): void {
                $deleted[] = [$path, $scope];
            }
        );
        $cache = $this->createMock(TypeListInterface::class);
        $cache->expects(self::once())->method('cleanType')->with('config');

        $count = (new SystemOptionsResetter($writer, $cache))->reset();

        self::assertSame(count(SystemOptionsResetter::PATHS), $count);
        self::assertSame(
            array_map(static fn (string $p): array => [$p, 'default'], SystemOptionsResetter::PATHS),
            $deleted
        );
    }

    public function testEveryFieldOfTheSystemOptionsSectionIsListed(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../../etc/adminhtml/system.xml');
        self::assertNotFalse($xml);
        $sections = $xml->xpath('//section[@id="yespo_cdp_options"]');
        self::assertIsArray($sections);
        $section = $sections[0];
        $fields = [];
        foreach ($section->group as $group) {
            foreach ($group->field as $field) {
                $fields[] = 'yespo_cdp_options/' . $group['id'] . '/' . $field['id'];
            }
        }

        $configOnly = array_diff(SystemOptionsResetter::PATHS, $fields);
        self::assertNotEmpty($configOnly, 'config-only values are still cleared by the reset');
        $buttons = array_diff($fields, SystemOptionsResetter::PATHS);
        self::assertSame(['yespo_cdp_options/advanced/reset_to_defaults'], array_values($buttons));
    }

    public function testNeverTouchesRuntimeStateOrApiUrls(): void
    {
        foreach (SystemOptionsResetter::PATHS as $path) {
            self::assertStringNotContainsString('yespo_cdp_options/integration/', $path);
            self::assertDoesNotMatchRegularExpression('/(_count|_since|detected_queue|miss_count)$/', $path);
        }
    }
}
