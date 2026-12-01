<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Helper;

/**
 * Subclasses a Magento model with real methods for the getters and setters it serves through __call.
 *
 * PHPUnit 12 dropped MockBuilder::addMethods() and can only configure methods the class declares, so a
 * mock of this subclass takes ->method('getCustomerEmail') the same way on PHPUnit 9.5, 10.5 and 12.5.
 */
class MagicMethodsDouble
{
    /** @var array<string, class-string> */
    private static array $classes = [];

    /**
     * @template T of object
     * @param class-string<T> $parent
     * @param string[] $methods
     * @return class-string<T>
     */
    public static function of(string $parent, array $methods): string
    {
        sort($methods);
        $key = $parent . '|' . implode(',', $methods);
        if (isset(self::$classes[$key])) {
            /** @var class-string<T> $cached */
            $cached = self::$classes[$key];

            return $cached;
        }

        $short = str_replace('\\', '_', $parent) . '_' . substr(hash('sha256', $key), 0, 8);
        $name  = 'YespoTestDouble\\' . $short;
        if (!class_exists($name, false)) {
            $body = '';
            foreach ($methods as $method) {
                $body .= 'public function ' . $method . '(...$arguments) { return null; } ';
            }
            $file = sys_get_temp_dir() . '/' . $short . '.php';
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            file_put_contents($file, '<?php namespace YespoTestDouble; class ' . $short . ' extends \\' . $parent . ' { ' . $body . '}');
            // phpcs:ignore Magento2.Security.IncludeFile
            require_once $file;
        }

        /** @var class-string<T> $name */
        self::$classes[$key] = $name;

        return $name;
    }
}
