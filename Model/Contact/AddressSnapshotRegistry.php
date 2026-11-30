<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

/**
 * Keeps address values between the save and delete events.
 */
class AddressSnapshotRegistry
{
    private const CAP = 1000;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $snapshots = [];

    /**
     * @var array<int, array{customer_id: int, store_id: int, website_id: int}>
     */
    private array $deletedDefaults = [];

    /**
     * @param int $addressId
     * @param array<string, mixed> $storedValues
     * @return void
     */
    public function remember(int $addressId, array $storedValues): void
    {
        if (count($this->snapshots) >= self::CAP) {
            $this->snapshots = [];
        }
        $this->snapshots[$addressId] = $storedValues;
    }

    /**
     * @param int $addressId
     * @return array<string, mixed>|null
     */
    public function take(int $addressId): ?array
    {
        $snapshot = $this->snapshots[$addressId] ?? null;
        unset($this->snapshots[$addressId]);
        return $snapshot;
    }

    /**
     * @param int $addressId
     * @param array{customer_id: int, store_id: int, website_id: int} $customer
     * @return void
     */
    public function rememberDeletedDefault(int $addressId, array $customer): void
    {
        if (count($this->deletedDefaults) >= self::CAP) {
            $this->deletedDefaults = [];
        }
        $this->deletedDefaults[$addressId] = $customer;
    }

    /**
     * @param int $addressId
     * @return array{customer_id: int, store_id: int, website_id: int}|null
     */
    public function takeDeletedDefault(int $addressId): ?array
    {
        $customer = $this->deletedDefaults[$addressId] ?? null;
        unset($this->deletedDefaults[$addressId]);
        return $customer;
    }
}
