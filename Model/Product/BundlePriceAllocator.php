<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Product;

/**
 * Splits a bundle price over its components.
 */
class BundlePriceAllocator
{
    /**
     * @param int $targetCents
     * @param list<array{qty: float, own: int, weight: int}> $lines
     * @param bool $distribute
     * @return array{units: list<int>, residual: int}
     */
    public function allocate(int $targetCents, array $lines, bool $distribute): array
    {
        if ($lines === []) {
            return ['units' => [], 'residual' => 0];
        }
        $targetCents = max(0, $targetCents);

        $totals = $distribute
            ? $this->distribute($targetCents, array_column($lines, 'weight'))
            : $this->keepOwn($targetCents, array_column($lines, 'own'));

        $units = [];
        foreach ($lines as $index => $line) {
            $qty     = $this->wholeQty($line['qty']);
            $units[] = $qty > 0
                ? intdiv($totals[$index], $qty)
                : (int) round($totals[$index] / max($line['qty'], 1.0));
        }

        $placed = 0;
        foreach ($lines as $index => $line) {
            $placed += $units[$index] * max($this->wholeQty($line['qty']), 0);
        }
        $leftover = $targetCents - $placed;
        if ($leftover <= 0) {
            return ['units' => $units, 'residual' => 0];
        }

        return $this->placeLeftover($leftover, $lines, $units, $totals);
    }

    /**
     * @param int $leftover
     * @param list<array{qty: float, own: int, weight: int}> $lines
     * @param list<int> $units
     * @param list<int> $totals
     * @return array{units: list<int>, residual: int}
     */
    private function placeLeftover(int $leftover, array $lines, array $units, array $totals): array
    {
        $candidates = [];
        foreach ($lines as $index => $line) {
            $qty = $this->wholeQty($line['qty']);
            if ($qty > 0) {
                $candidates[$index] = $qty;
            }
        }
        if ($candidates === []) {
            return ['units' => $units, 'residual' => $leftover];
        }

        $exact = null;
        foreach ($candidates as $index => $qty) {
            if ($leftover % $qty === 0 && ($exact === null || $totals[$index] > $totals[$exact])) {
                $exact = $index;
            }
        }
        if ($exact !== null) {
            $units[$exact] += intdiv($leftover, $candidates[$exact]);
            return ['units' => $units, 'residual' => 0];
        }

        $best = array_keys($candidates, min($candidates), true)[0];
        $units[$best] += intdiv($leftover, $candidates[$best]);

        return ['units' => $units, 'residual' => $leftover % $candidates[$best]];
    }

    /**
     * @param int $target
     * @param list<int> $weights
     * @return list<int>
     */
    private function distribute(int $target, array $weights): array
    {
        $weights = array_values(array_map(static fn (int $w): int => max(0, $w), $weights));
        $sum     = array_sum($weights);
        if ($sum === 0) {
            $weights = array_fill(0, count($weights), 1);
            $sum     = count($weights);
        }

        $shares     = [];
        $remainders = [];
        $given      = 0;
        foreach ($weights as $index => $weight) {
            $exact               = $target * $weight;
            $shares[$index]      = intdiv($exact, $sum);
            $remainders[$index]  = $exact % $sum;
            $given              += $shares[$index];
        }

        $left = $target - $given;
        arsort($remainders);
        foreach (array_keys($remainders) as $index) {
            if ($left <= 0) {
                break;
            }
            $shares[$index]++;
            $left--;
        }

        return $shares;
    }

    /**
     * @param int $target
     * @param list<int> $own
     * @return list<int>
     */
    private function keepOwn(int $target, array $own): array
    {
        $own  = array_values(array_map(static fn (int $v): int => max(0, $v), $own));
        $diff = $target - array_sum($own);
        if ($diff !== 0) {
            $largest        = array_keys($own, max($own), true)[0];
            $own[$largest]  = max(0, $own[$largest] + $diff);
        }

        return $own;
    }

    /**
     * @param float $qty
     * @return int
     */
    private function wholeQty(float $qty): int
    {
        return $qty > 0 && abs($qty - round($qty)) < 0.00001 ? (int) round($qty) : 0;
    }
}
