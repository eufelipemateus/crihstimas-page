<?php

namespace App\Services\Christmas;

/** Durable autonomous avatar and snowman; never changes tree rewards. */
final class SharedAvatar
{
    public const DURATIONS = ['walk' => 25_000, 'capy' => 20_000, 'build' => 12_000, 'chase' => 22_000];
    public const IMPACT_MS = 7_650;
    public const COMPLETE = 10;

    public const RESET_BURST_MS = 650;

    public static function initial(): array
    {
        return [
            'stage' => 0, 'side' => -1, 'cold' => false,
            'active' => null, 'due_at_ms' => null, 'reset_pending' => false,
            'snowman_rules' => 1, 'snowman_reset' => null,
            'gift_hold_until_ms' => null,
        ];
    }

    private static function interval(array $state): int
    {
        return $state['cold'] ? 60_000 : 300_000;
    }

    /** Only a visible visit owns the stage. Building still resets immediately. */
    public static function holdForGift(array &$state, int $now): ?int
    {
        $visit = $state['active'];
        if ($visit === null || ! in_array($visit['kind'], ['walk', 'capy', 'chase'], true)
            || $now < $visit['starts_at_ms'] || $now >= $visit['ends_at_ms']) {
            return null;
        }

        $state['gift_hold_until_ms'] = $visit['ends_at_ms'];
        if ($visit['kind'] !== 'chase') {
            // Reset a parked snowman without interrupting a normal walk.
            self::resetForGift($state, $now);
            $state['gift_hold_until_ms'] = $visit['ends_at_ms'];
        }

        return $visit['ends_at_ms'];
    }

    public static function finishGiftHold(array &$state, int $now): void
    {
        $end = $state['gift_hold_until_ms'] ?? null;
        if ($end === null || $now < $end) {
            return;
        }
        $state['gift_hold_until_ms'] = null;
        if (($state['active']['kind'] ?? null) === 'chase') {
            // Original chase exits at the opposite side before the reset.
            $state['side'] = -$state['active']['side'];
            self::resetForGift($state, $end, $now - $end < self::RESET_BURST_MS);
        } else {
            $state['active'] = null;
            $state['due_at_ms'] = $end + self::interval($state);
        }
    }

    /** Immediate reset when there is no running chase. */
    public static function resetForGift(array &$state, int $now, bool $emitBurst = true): void
    {
        $visit = $state['active'];
        $snowVisit = in_array($visit['kind'] ?? null, ['build', 'chase'], true);
        if ($emitBurst && $state['stage'] > 0) {
            $state['snowman_reset'] = [
                'at_ms' => $now,
                'side' => $state['side'],
                'chase_age_ms' => ($visit['kind'] ?? null) === 'chase' && $visit['starts_at_ms'] <= $now && $now < $visit['ends_at_ms']
                    ? $now - $visit['starts_at_ms'] : null,
            ];
        }
        $state['stage'] = 0;
        $state['side'] = -1;
        $state['reset_pending'] = false;
        $state['gift_hold_until_ms'] = null;
        if ($snowVisit) {
            $state['active'] = null;
            $state['due_at_ms'] = $now + self::interval($state);
        } elseif ($visit !== null) {
            // The ordinary avatar walk is not a snowman encounter.
            $state['active']['side'] = -1;
        }
    }

    /** Repair impossible legacy cosmetic stages without resetting the world. */
    public static function normalize(array &$state, array $tree, int $now): void
    {
        $legacy = ! isset($state['snowman_rules']);
        $state += self::initial();
        if (! $legacy) {
            return;
        }
        $lastGift = $tree['last_gift_ms'];
        $visit = $state['active'];
        // Even an immediately available first visit needs an impact, and
        // subsequent stages require a full build plus the 60-second interval.
        $minimum = self::IMPACT_MS + max(0, $state['stage'] - 1) * (self::DURATIONS['build'] + 60_000);
        $impossibleStage = $state['stage'] > 0 && $now - $lastGift < $minimum;
        $oldVisit = in_array($visit['kind'] ?? null, ['build', 'chase'], true)
            && $visit['starts_at_ms'] < $lastGift;
        if ($state['reset_pending'] || (($tree['received'] ?? 0) > 0 && ($impossibleStage || $oldVisit))) {
            self::resetForGift($state, $now, false);
        }
    }

    public static function advance(array &$state, array $tree, bool $busy, int $now, bool $capySleeping = false, int $lead = 0): void
    {
        if (($state['snowman_reset']['at_ms'] ?? PHP_INT_MAX) <= $now - self::RESET_BURST_MS) {
            $state['snowman_reset'] = null;
        }
        self::finishGiftHold($state, $now);
        $oldCold = $state['cold'];
        $state['cold'] = $oldCold ? $tree['snow'] > 0.45 : $tree['snow'] >= 0.65;
        if ($state['due_at_ms'] !== null && $state['active'] === null && $oldCold !== $state['cold']) {
            $state['due_at_ms'] = max(0, $state['due_at_ms'] - ($oldCold ? 60_000 : 300_000) + self::interval($state));
        }

        if (($state['gift_hold_until_ms'] ?? 0) > $now) {
            return;
        }

        $visit = $state['active'];
        if ($visit !== null) {
            $age = $now - $visit['starts_at_ms'];
            if ($visit['kind'] === 'build' && $age >= self::IMPACT_MS) {
                $state['stage'] = min(self::COMPLETE, $visit['stage_before'] + 1);
            }
            $finished = $now >= $visit['ends_at_ms'];
            $weatherChanged = (in_array($visit['kind'], ['build', 'chase'], true) && ! $state['cold'])
                || ($visit['kind'] === 'capy' && (! $capySleeping || $state['cold']));
            if ($finished || $busy || $weatherChanged) {
                if ($finished && $visit['kind'] === 'chase') {
                    $state['side'] = -$visit['side'];
                }
                if ($state['reset_pending']) {
                    $state['stage'] = 0;
                    $state['side'] = -1;
                    $state['reset_pending'] = false;
                }
                $state['active'] = null;
                $state['due_at_ms'] = $now + self::interval($state);
            }
        }
        if ($busy) {
            $state['due_at_ms'] = $now + self::interval($state);

            return;
        }
        $state['due_at_ms'] ??= $now + self::interval($state);
        if ($state['active'] !== null || $now < $state['due_at_ms']) {
            return;
        }
        // Missed visits never accumulate while offline. Start at observation time.
        $kind = $state['cold'] ? ($state['stage'] === self::COMPLETE ? 'chase' : 'build') : ($capySleeping ? 'capy' : 'walk');
        $state['active'] = [
            'kind' => $kind, 'starts_at_ms' => $now + $lead,
            'ends_at_ms' => $now + $lead + self::DURATIONS[$kind],
            'stage_before' => $state['stage'], 'side' => $state['side'],
        ];
    }

    public static function publicState(array $state): array
    {
        return [
            'stage' => $state['stage'], 'side' => $state['side'], 'cold' => $state['cold'],
            'active' => $state['active'], 'reset_pending' => $state['reset_pending'],
            'snowman_reset' => $state['snowman_reset'] ?? null,
            'gift_hold_until_ms' => $state['gift_hold_until_ms'] ?? null,
        ];
    }
}
