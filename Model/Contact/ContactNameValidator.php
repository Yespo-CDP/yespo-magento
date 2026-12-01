<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

/**
 * Checks a first or last name against the Yespo contact name rules.
 */
class ContactNameValidator
{
    private const MAX_LENGTH = 40;

    private const MAX_DIGITS = 3;

    private const SHORT_WORD_LENGTH = 3;

    private const MAX_FIRST_NAME_WORDS_PER_KIND = 3;

    private const WORD_PATTERN = "/^[\\p{L}\\p{M}\\d]+(?:['\u{2019}\u{02BC}-][\\p{L}\\p{M}\\d]+)*\\.?$/u";

    /**
     * @param string $name
     * @param bool $isFirstName
     * @return string|null
     */
    public function sanitize(string $name, bool $isFirstName): ?string
    {
        $name = trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, self::MAX_LENGTH, 'UTF-8'));
        if (preg_match('/\p{L}/u', $name) !== 1 || preg_match_all('/\d/u', $name) > self::MAX_DIGITS) {
            return null;
        }

        $longWords  = 0;
        $shortWords = 0;
        foreach (explode(' ', $name) as $word) {
            if (preg_match(self::WORD_PATTERN, $word) !== 1) {
                return null;
            }
            $length = mb_strlen(rtrim($word, '.'), 'UTF-8');
            if ($length > self::SHORT_WORD_LENGTH) {
                if (str_ends_with($word, '.')) {
                    return null;
                }
                $longWords++;
            } else {
                $shortWords++;
            }
        }

        if ($isFirstName
            && ($longWords > self::MAX_FIRST_NAME_WORDS_PER_KIND || $shortWords > self::MAX_FIRST_NAME_WORDS_PER_KIND)
        ) {
            return null;
        }

        return $name;
    }
}
