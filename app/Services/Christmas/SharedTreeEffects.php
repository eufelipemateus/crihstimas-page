<?php

namespace App\Services\Christmas;

/**
 * Persistent authoritative cosmetic lane. Never changes paid lamp deadlines,
 * balances or inventory. Only the currently active interval is sent to WASM.
 */
final class SharedTreeEffects
{
    private const DURATIONS = [
        'heart' => 11985,
        'coins' => 5000,
        'tree_wave' => 4800,
        'mini_lion' => 5000,
        'meteors' => 11000,
        'magic' => 6000,
    ];

    private const GIFTS = [
        'friendship_bond' => 'heart',
        'golden_treasure' => 'coins',
        'christmas_tree' => 'tree_wave',
        'wild_guardian' => 'mini_lion',
        'cosmic_portal' => 'meteors',
    ];

    private const PRIORITY = ['heart' => 6, 'meteors' => 5, 'magic' => 4, 'coins' => 3, 'tree_wave' => 3, 'mini_lion' => 3];

    public static function initial(bool $full = false): array
    {
        return ['active' => null, 'pending' => [], 'sequence' => 0, 'full' => $full, 'completed_at_ms' => null, 'clock_ms' => 0];
    }

    private static function enqueue(array &$state, string $kind, int $now, int $lead = 0): void
    {
        if (count($state['pending']) >= 16) {
            return;
        }
        $state['pending'][] = ['kind' => $kind, 'requested_at_ms' => $now, 'lead_ms' => $lead];
    }

    public static function gift(array &$state, string $gift, int $quantity, int $now, int $lead = 0): void
    {
        $kind = self::GIFTS[$gift] ?? null;
        if ($kind === null || $quantity <= 0) {
            return;
        }
        $now = max($now, $state['clock_ms']);
        self::advance($state, $now);
        $count = $kind === 'heart' ? min(3, $quantity) : 1;
        for ($i = 0; $i < $count; $i++) {
            self::enqueue($state, $kind, $now, $lead);
        }
        self::advance($state, $now);
    }

    public static function observe(array &$state, array $tree, int $now, int $lead = 0): void
    {
        $full = $tree['capacity'] > 0 && $tree['lit'] === $tree['capacity'];
        if (! $full) {
            $state['completed_at_ms'] = null;
            $state['pending'] = array_values(array_filter($state['pending'], fn ($entry) => $entry['kind'] !== 'magic'));
            if (($state['active']['kind'] ?? null) === 'magic') {
                $state['active'] = null;
            }
        } else {
            // Keep the continuous light-show clock server-owned, including reloads.
            $state['completed_at_ms'] ??= $now + $lead;
            if (! $state['full']) {
                self::enqueue($state, 'magic', $now, $lead);
            }
        }
        $state['full'] = $full;
        self::advance($state, $now);
    }

    private static function advance(array &$state, int $now): void
    {
        $now = max($now, $state['clock_ms']);
        $cursor = $state['clock_ms'];
        while (true) {
            if ($state['active'] !== null) {
                $end = $state['active']['ends_at_ms'];
                if ($end > $now) {
                    break;
                }
                $cursor = max($cursor, $end);
                $state['active'] = null;
            }
            $selected = null;
            foreach ($state['pending'] as $index => $entry) {
                if ($entry['requested_at_ms'] > $now) {
                    continue;
                }
                if ($selected === null || self::PRIORITY[$entry['kind']] > self::PRIORITY[$state['pending'][$selected]['kind']]) {
                    $selected = $index;
                }
            }
            if ($selected === null) {
                break;
            }
            $entry = array_splice($state['pending'], $selected, 1)[0];
            $lead = $entry['lead_ms'] ?? 0;
            $start = $lead > 0 ? max($now, $cursor, $entry['requested_at_ms']) + $lead : max($cursor, $entry['requested_at_ms']);
            $state['active'] = [
                'id' => ++$state['sequence'],
                'kind' => $entry['kind'],
                'starts_at_ms' => $start,
                'ends_at_ms' => $start + self::DURATIONS[$entry['kind']],
            ];
        }
        $state['clock_ms'] = $now;
    }

    public static function publicState(array $state): array
    {
        return ['protocol' => 1, 'active' => $state['active'], 'completed_at_ms' => $state['completed_at_ms'] ?? null];
    }
}
