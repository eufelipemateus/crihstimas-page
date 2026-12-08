<?php

namespace App\Services\Christmas;

/** Bounded, durable independent web fairy lane. No worker sleeps or browser RNG. */
final class SharedFairies
{
    public const GIFT = 'fairy_dust';
    public const FLIGHT_MS = 20_000;
    public const GAP_MS = 650;
    public const COOLDOWN_MS = 60_000;
    public const MAX_PENDING = 128;

    public static function initial(): array
    {
        return [
            'clock_ms' => null, 'next_launch_ms' => 0, 'serial' => 0,
            'flights' => [], 'pending' => [], 'dance_pending' => [],
            'dance' => null, 'next_dance_ms' => 0, 'combos' => [],
            'settled' => [0, 0, 0, 0],
        ];
    }

    public static function accepts(array $state, int $quantity = 1): bool
    {
        return count($state['pending']) + count($state['dance_pending']) + min($quantity, 9) <= self::MAX_PENDING;
    }

    public static function gift(array &$state, int $version, int $now, ?string $sender, int $quantity = 1, ?int $wallNow = null, int $lead = 0): void
    {
        $wallNow ??= $now;
        self::advance($state, $now, $wallNow);
        $state['lead_ms'] = $lead;
        if (! self::accepts($state, $quantity)) {
            throw new \LogicException('Christmas fairy queue is full.');
        }
        $sender ??= 'Mundo Azul';
        if (! isset($state['combos'][$sender]) && count($state['combos']) >= 128) {
            uasort($state['combos'], fn ($a, $b) => $a['at'] <=> $b['at']);
            unset($state['combos'][array_key_first($state['combos'])]);
        }
        $count = ($state['combos'][$sender]['count'] ?? 0) + $quantity;
        if ($count >= 10) {
            unset($state['combos'][$sender]);
            $state['pending'] = [];
            $state['dance_pending'][] = $version;
        } else {
            $state['combos'][$sender] = ['count' => $count, 'at' => $wallNow];
            if ($state['dance'] === null && $state['dance_pending'] === []) {
                for ($id = $version - $quantity + 1; $id <= $version; $id++) {
                    $state['pending'][] = $id;
                }
            }
        }
        self::advance($state, $now, $wallNow);
    }

    public static function advance(array &$state, int $now, ?int $wallNow = null): void
    {
        $t = $state['clock_ms'] ?? $now;
        if ($t > $now) {
            return;
        }
        while (true) {
            foreach ($state['flights'] as $slot => $flight) {
                if ($flight['starts_at_ms'] + self::FLIGHT_MS <= $t) {
                    $color = $flight['color'];
                    $state['settled'][$color] = min(1024, $state['settled'][$color] + 38);
                    unset($state['flights'][$slot]);
                }
            }
            if ($state['dance'] !== null && $state['dance']['starts_at_ms'] + self::FLIGHT_MS <= $t) {
                $state['dance'] = null;
                foreach ($state['settled'] as &$count) {
                    $count = min(1024, $count + 76);
                }
                unset($count);
            }
            $danceReady = $state['dance_pending'] !== [] && $t >= $state['next_dance_ms'];
            if ($state['dance'] === null && $danceReady && $state['flights'] === []) {
                $lead = $state['lead_ms'] ?? 0;
                $start = $lead > 0 ? max($t, $now) + $lead : $t;
                $state['dance'] = ['id' => array_shift($state['dance_pending']), 'starts_at_ms' => $start];
                $state['next_dance_ms'] = $start + self::COOLDOWN_MS;
            } elseif ($state['dance'] === null && ! $danceReady && $state['pending'] !== []
                && count($state['flights']) < 8 && $t >= $state['next_launch_ms']) {
                for ($slot = 0; isset($state['flights'][$slot]); $slot++) {
                    // First free stable rig slot.
                }
                $serial = $state['serial']++;
                $lead = $state['lead_ms'] ?? 0;
                $launch = $lead > 0 ? max($t, $now) : $t;
                $state['flights'][$slot] = [
                    'id' => array_shift($state['pending']), 'slot' => $slot, 'starts_at_ms' => $launch + $lead,
                    'color' => ($serial + intdiv($serial, 4)) % 4,
                    'side' => $serial % 2 === 0 ? -1 : 1,
                ];
                $state['next_launch_ms'] = $launch + self::GAP_MS;
            }
            if ($t === $now) {
                break;
            }
            $next = $now;
            foreach ($state['flights'] as $flight) {
                $next = min($next, $flight['starts_at_ms'] + self::FLIGHT_MS);
            }
            if ($state['dance'] !== null) {
                $next = min($next, $state['dance']['starts_at_ms'] + self::FLIGHT_MS);
            } else {
                if ($state['dance_pending'] !== [] && $state['next_dance_ms'] > $t) {
                    $next = min($next, $state['next_dance_ms']);
                }
                if (! $danceReady && $state['pending'] !== [] && count($state['flights']) < 8) {
                    $next = min($next, max($t + 1, $state['next_launch_ms']));
                }
            }
            $t = $next;
        }
        $state['clock_ms'] = $now;
        $state['combos'] = array_filter($state['combos'], fn ($combo) => ($wallNow ?? $now) - $combo['at'] <= 30_000);
    }

    public static function observeWinter(array &$state): void
    {
        $state['settled'] = [0, 0, 0, 0];
        $state['combos'] = [];
    }

    public static function publicState(array $state): array
    {
        return [
            'flights' => array_values($state['flights']),
            'pending_count' => count($state['pending']),
            'dance_pending_count' => count($state['dance_pending']),
            'dance' => $state['dance'],
            'settled' => $state['settled'],
        ];
    }
}
