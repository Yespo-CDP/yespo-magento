<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

/**
 * Reads the rejected contacts from a bulk response.
 */
class FailedContactsExtractor
{
    /**
     * @param array<mixed> $response
     * @return list<array<string, mixed>>
     */
    public function extract(array $response): array
    {
        $failedContacts = $response['failedContacts'] ?? null;
        if (!is_array($failedContacts) || $failedContacts === []) {
            return [];
        }
        if (isset($failedContacts['error']) || isset($failedContacts['channels'])) {
            /** @var array<string, mixed> $failedContacts */
            return [$failedContacts];
        }

        $result = [];
        foreach ($failedContacts as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $result[] = $entry;
            }
        }
        return $result;
    }

    /**
     * @param list<array<string, mixed>> $failedContacts
     * @return string
     */
    public function describe(array $failedContacts): string
    {
        $errors = [];
        foreach ($failedContacts as $entry) {
            $error    = $entry['error'] ?? null;
            $errors[] = is_scalar($error) && (string) $error !== ''
                ? (string) $error
                : (string) json_encode($entry, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr(implode('; ', array_unique($errors)), 0, 1000, 'UTF-8');
    }

    /**
     * @param list<array<string, mixed>> $failedContacts
     * @return string
     */
    public function describeErrors(array $failedContacts): string
    {
        $errors = [];
        foreach ($failedContacts as $entry) {
            $error    = $entry['error'] ?? null;
            $errors[] = is_scalar($error) && (string) $error !== '' ? (string) $error : 'no error text';
        }

        return mb_substr(implode('; ', array_unique($errors)), 0, 1000, 'UTF-8');
    }
}
