<?php

namespace App\Services\Christmas;

/**
 * Rare autonomous scenery, below every paid presentation in priority.
 * Persist one decision per 30-second bucket. Never replay missed checks
 * after downtime: the conditions in past tree snapshots are not known.
 */
final class SharedAmbient
{
    public const DURATIONS = ['santa' => 9_200, 'bird' => 8_000];

    public static function initial(): array
    {
        return [
            'active' => null,
            'last_check_bucket' => null,
            'last_santa_ms' => null,
            'last_bird_ms' => null,
        ];
    }

    public static function advance(array &$state, array $tree, bool $busy, int $now, int $chance, int $santaCooldown, int $lead = 0): void
    {
        $full = $tree['capacity'] > 0 && $tree['lit'] === $tree['capacity'];
        $cold = $tree['lit'] === 0 && $tree['snow'] > 0.75;
        $kind = $full ? 'santa' : ($cold ? 'bird' : null);
        $chance = max(0, min(1000, $chance));
        $state['last_santa_ms'] ??= $now;
        $state['last_bird_ms'] ??= $now;
        if ($state['active'] !== null && ($busy || $chance === 0
            || $state['active']['kind'] !== $kind || $state['active']['ends_at_ms'] <= $now)) {
            $state['active'] = null;
        }

        $bucket = intdiv($now, 30_000);
        if ($state['last_check_bucket'] !== null && $bucket <= $state['last_check_bucket']) {
            return;
        }
        $state['last_check_bucket'] = $bucket;
        if ($busy || $kind === null || $state['active'] !== null || $chance === 0) {
            return;
        }
        $cooldown = $kind === 'santa' ? max(60_000, $santaCooldown) : 90_000;
        $key = 'last_'.$kind.'_ms';
        if ($now - $state[$key] < $cooldown) {
            return;
        }
        // 7 hex digits fit a signed 32-bit integer too.
        $roll = hexdec(substr(hash('sha256', 'christmas:ambient:'.$kind.':'.$bucket), 0, 7)) % 1000;
        if ($roll >= $chance) {
            return;
        }
        $state[$key] = $now;
        $state['active'] = [
            'kind' => $kind,
            'starts_at_ms' => $now + $lead,
            'ends_at_ms' => $now + $lead + self::DURATIONS[$kind],
        ];
    }

    public static function publicState(array $state): array
    {
        return ['active' => $state['active']];
    }
}
