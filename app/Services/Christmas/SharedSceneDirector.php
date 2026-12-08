<?php

namespace App\Services\Christmas;

/**
 * Opt-in web timeline. The SQL world row is the durable checkpoint and
 * serialization boundary; Redis jobs advance it even without viewers.
 * The main stage manages solo Nana, Reindeer, Saci, Donut and Neymar.
 * Parallel capybara/fairy lanes share a persistent exclusive-stage clock.
 */
final class SharedSceneDirector
{
    public const DURATIONS = [
        'nana' => 20_000,
        'reindeer' => 34_000,
        'saci_mischief' => 24_000,
        'donut' => 8_200,
        'neymar' => 22_000,
        'avalanche' => 49_500, // 25 s wait + 24.5 s original choreography
    ];

    public const MAX_PENDING = 128;

    // Stable IDs from Bevy foreground_physics::BALLS, in a fixed web route.
    // The renderer uses exactly this order, never a local physics sort.
    public const RED_BALLS = [22, 15, 9, 3, 1, 19, 13, 7, 20, 5, 11, 17, 8, 24];

    public const GOLD_BALLS = [0, 2, 4, 6, 10, 12, 14, 16, 18, 21, 23];

    public const AVALANCHE_CAPTURE_MS = 47_450;

    public const AVALANCHE_DELAY_MS = 25_000;

    private const ONCE = ['saci_mischief', 'donut'];

    private const JOINT = ['saci_guard', 'saci_duel'];

    private const EXCLUSIVE = ['avalanche', 'neymar', 'saci_guard', 'saci_duel', 'nana_hug', 'nana_magic', 'loot_party', 'nana_five', 'nana_hug_five', 'nana_magic_avatar', 'nana_magic_group'];

    private const COMBO_WINDOW_MS = 15_000;

    public static function enabled(): bool
    {
        return (bool) config('christmas.shared_scene_enabled', false);
    }

    public static function initial(): array
    {
        return [
            'revision' => 0,
            'active' => null,
            'suspended' => null,
            'stage_clock_ms' => null,
            'last_fairy_at_ms' => null,
            'party_played' => false,
            'party_pending' => null,
            'ambient' => SharedAmbient::initial(),
            'avatar' => SharedAvatar::initial(),
            'lane_pause_total_ms' => 0,
            'lane_paused_at_ms' => null,
            'pending' => [],
            'last_finished_at_ms' => 0,
            'winter_cycle' => 0,
            'winter_complete' => false,
            'inventory' => self::initialInventory(),
            'capybara' => SharedCapybara::initial(),
            'fairies' => SharedFairies::initial(),
        ];
    }

    private static function initialInventory(): array
    {
        return [
            'hat_stolen' => false,
            'donut_stolen' => false,
            'stolen_red_ornaments' => [],
            'donut_impact_at_ms' => null,
            'stolen_gold_ornaments' => [],
            'stolen_presents' => [],
            'premium_prepared' => false,
        ];
    }

    public static function normalize(array $scene): array
    {
        // Upgrade the previous Nana/Reindeer checkpoint without replay.
        $scene += self::initial();
        $scene['inventory'] += self::initialInventory();

        return $scene;
    }

    public static function blocked(array $scene, string $gift): bool
    {
        if (! in_array($gift, self::ONCE, true)) {
            return false;
        }

        $flag = $gift === 'donut' ? 'donut_stolen' : 'hat_stolen';
        if ($scene['inventory'][$flag] || ($scene['active']['kind'] ?? null) === $gift || ($scene['suspended']['kind'] ?? null) === $gift) {
            return true;
        }

        foreach (array_merge($scene['pending'], array_filter([$scene['active'], $scene['suspended']])) as $entry) {
            if ($entry['kind'] === $gift || ($gift === 'saci_mischief' && in_array($entry['kind'], self::JOINT, true))
                || ($gift === 'donut' && $entry['kind'] === 'saci_duel')) {
                return true;
            }
        }

        return false;
    }

    public static function accepts(array $scene, string $gift, int $quantity = 1): bool
    {
        if ($gift === SharedFairies::GIFT) {
            return SharedFairies::accepts($scene['fairies'], $quantity);
        }
        return ! isset(self::DURATIONS[$gift])
            || self::blocked($scene, $gift)
            || count($scene['pending']) + (in_array($gift, self::ONCE, true) ? 1 : $quantity) <= self::MAX_PENDING;
    }

    public static function enqueue(array &$scene, string $gift, int $version, int $now, ?string $sender, int $quantity = 1, int $lead = 0): void
    {
        self::advance($scene, $now);
        // Every committed gift lights or protects the tree; a future
        // complete winter must be detected even after a long outage.
        $scene['winter_complete'] = false;
        $laneNow = self::laneNow($scene, $now);
        $beforeCapybara = $scene['capybara'];
        for ($i = 0; $i < $quantity; $i++) {
            SharedCapybara::gift($scene['capybara'], $gift, $laneNow, $sender, $lead);
        }
        if ($beforeCapybara !== $scene['capybara']) {
            $scene['revision']++;
        }
        if ($gift === SharedFairies::GIFT) {
            $scene['last_fairy_at_ms'] = $now;
            SharedFairies::gift($scene['fairies'], $version, $laneNow, $sender, $quantity, $now, $lead);
            $scene['revision']++;
        }
        if (! isset(self::DURATIONS[$gift]) || self::blocked($scene, $gift)) {
            self::combineHeists($scene, $now);
            self::advance($scene, $now);

            return;
        }
        if (! self::accepts($scene, $gift, $quantity)) {
            throw new \LogicException('Christmas presentation queue is full.');
        }

        if ($gift === 'avalanche') {
            $scene['inventory']['premium_prepared'] = true;
        }
        $visit = $scene['avatar']['active'];
        $guest = $visit !== null && in_array($visit['kind'], ['walk', 'capy'], true)
            && $visit['starts_at_ms'] <= $now && $now < $visit['ends_at_ms'];
        $units = in_array($gift, self::ONCE, true) ? 1 : $quantity;
        for ($i = 0; $i < $units; $i++) {
            $entry = [
                'id' => $version - $quantity + 1 + $i,
                'kind' => $gift,
                'requested_at_ms' => $now,
                'duration_ms' => self::DURATIONS[$gift],
                'sender' => $sender ?? 'Mundo Azul',
                'lead_ms' => $lead,
            ];
            // Reserve one live visitor for the first paid request only.
            if ($guest && $i === 0 && in_array($gift, ['nana', 'saci_mischief'], true)) {
                $entry['avatar_guest'] = true;
                $scene['avatar']['active'] = null;
                $scene['avatar']['due_at_ms'] = $now + 300_000;
            }
            $scene['pending'][] = $entry;
        }
        $scene['revision']++;
        self::combineHeists($scene, $now);
        self::advance($scene, $now);
    }

    private static function combineHeists(array &$scene, int $now): void
    {
        // Only unstarted paid requests may be combined. Never undo a capture.
        if ($scene['inventory']['hat_stolen']) {
            return;
        }
        $saci = $donut = null;
        foreach ($scene['pending'] as $index => $entry) {
            if ($now - $entry['requested_at_ms'] >= self::COMBO_WINDOW_MS) {
                continue;
            }
            if ($entry['kind'] === 'saci_mischief') {
                $saci = $index;
            } elseif ($entry['kind'] === 'donut') {
                $donut = $index;
            }
        }
        if ($saci === null) {
            return;
        }
        $fairy = $scene['last_fairy_at_ms'];
        if ($fairy !== null && $now - $fairy < self::COMBO_WINDOW_MS) {
            unset($scene['pending'][$saci]['avatar_guest']);
            $scene['pending'][$saci]['kind'] = 'saci_guard';
            $scene['pending'][$saci]['duration_ms'] = 18_000;
            $scene['last_fairy_at_ms'] = null;
        } elseif ($donut !== null && ! $scene['inventory']['donut_stolen']) {
            unset($scene['pending'][$saci]['avatar_guest']);
            $scene['pending'][$saci]['kind'] = 'saci_duel';
            $scene['pending'][$saci]['duration_ms'] = 20_000;
            unset($scene['pending'][$donut]);
            $scene['pending'] = array_values($scene['pending']);
        } else {
            return;
        }
        $scene['revision']++;
    }

    public static function advance(array &$scene, int $now): void
    {
        self::advanceStage($scene, $now);
    }

    private static function laneNow(array $scene, int $now): int
    {
        return max(0, min($now, $scene['lane_paused_at_ms'] ?? $now) - $scene['lane_pause_total_ms']);
    }

    // Called at every stage boundary, including historical boundaries when
    // catching up after downtime. Never derive paused time from worker ticks.
    private static function syncLanes(array &$scene, int $now): void
    {
        $beforeCapybara = $scene['capybara'];
        $beforeFairies = SharedFairies::publicState($scene['fairies']);
        $laneNow = self::laneNow($scene, $now);
        SharedCapybara::advance($scene['capybara'], $laneNow);
        SharedFairies::advance($scene['fairies'], $laneNow, $now);

        // Exclusive premium and Neymar performances freeze both parallel
        // lanes. Sleeping capybaras are frozen as well for a single clock.
        $exclusive = in_array($scene['active']['kind'] ?? null, self::EXCLUSIVE, true);
        $wasPaused = $scene['lane_paused_at_ms'] !== null;
        if ($exclusive && ! $wasPaused) {
            $scene['lane_paused_at_ms'] = $now;
        } elseif (! $exclusive && $wasPaused) {
            $scene['lane_pause_total_ms'] += $now - $scene['lane_paused_at_ms'];
            $scene['lane_paused_at_ms'] = null;
        }

        if ($wasPaused !== $exclusive || $beforeCapybara !== $scene['capybara']
            || $beforeFairies !== SharedFairies::publicState($scene['fairies'])) {
            $scene['revision']++;
        }
    }

    private static function readyAt(array $entry): int
    {
        return $entry['requested_at_ms'] + match ($entry['kind']) {
            'avalanche' => self::AVALANCHE_DELAY_MS,
            'saci_mischief', 'donut' => self::COMBO_WINDOW_MS,
            default => 0,
        };
    }

    private static function nextAvalanche(array $scene): ?int
    {
        foreach ($scene['pending'] as $index => $entry) {
            if ($entry['kind'] === 'avalanche') {
                return $index;
            }
        }

        return null;
    }

    private static function start(array &$scene, int $index, int $now, int $horizon): void
    {
        $next = array_splice($scene['pending'], $index, 1)[0];
        if ($next['kind'] === 'nana') {
            // The server selects the encounter once. Resume never reselects.
            $laneNow = self::laneNow($scene, $now);
            $capy = $scene['capybara'];
            $age = $capy['started_at_ms'] === null ? -1 : $laneNow - $capy['started_at_ms'];
            $guest = $next['avatar_guest'] ?? false;
            unset($next['avatar_guest']);
            $fairyCount = ($scene['fairies']['dance']['starts_at_ms'] ?? PHP_INT_MAX) <= $laneNow ? 8 : count(array_filter($scene['fairies']['flights'], fn ($flight) => $flight['starts_at_ms'] <= $laneNow));
            if ($fairyCount > 0) {
                $next['kind'] = ! $guest ? 'nana_magic' : ($fairyCount >= 2 ? 'nana_magic_group' : 'nana_magic_avatar');
                $next['duration_ms'] = $next['kind'] === 'nana_magic_group' ? 25_000 : 20_000;
            } elseif ($capy['female_at_ms'] === null && $age >= SharedCapybara::SLEEP_START
                && $age + 20_500 < SharedCapybara::SLEEP_END) {
                $next['kind'] = $guest ? 'nana_hug_five' : 'nana_hug';
                $next['duration_ms'] = $guest ? 30_000 : 20_000;
            } elseif ($guest) {
                $next['kind'] = 'nana_five';
                $next['duration_ms'] = 15_000;
            }
        }
        // Preparation does not occupy the stage. Preserve the original
        // age convention so the renderer starts directly at Snowball.
        $lead = $next['lead_ms'] ?? 0;
        unset($next['lead_ms']);
        $visible = $lead > 0 ? max($now, $horizon) + $lead : $now;
        $start = $visible - ($next['kind'] === 'avalanche' ? self::AVALANCHE_DELAY_MS : 0);
        $scene['active'] = $next + [
            'starts_at_ms' => $start,
            'ends_at_ms' => $start + $next['duration_ms'],
        ];
        if ($lead > 0) {
            $scene['active']['visible_at_ms'] = $visible;
        }
        if ($next['kind'] === 'saci_mischief') {
            $scene['active']['route'] = array_values(array_diff(
                self::RED_BALLS, $scene['inventory']['stolen_red_ornaments']
            ));
        }
        if ($next['kind'] === 'avalanche') {
            $reserved = $scene['suspended']['route'] ?? [];
            $scene['active']['loot'] = self::avalancheLoot($scene['inventory'], $reserved);
            $scene['inventory']['premium_prepared'] = true;
        }
        $scene['revision']++;
    }

    private static function advanceStage(array &$scene, int $now): void
    {
        // Older checkpoints already have an active start, including the
        // schema-6 waiting slot. Upgrade without replaying that scene.
        $t = $scene['stage_clock_ms'] ?? min($now, $scene['fairies']['clock_ms'] ?? $now);
        if ($t > $now) {
            return;
        }
        while (true) {
            self::syncLanes($scene, $t);
            $premiumIndex = self::nextAvalanche($scene);
            $premiumAt = $premiumIndex === null ? PHP_INT_MAX : self::readyAt($scene['pending'][$premiumIndex]);
            $active = $scene['active'];
            if ($active !== null) {
                $end = $active['ends_at_ms'];
                $interrupt = $active['kind'] === 'avalanche' ? PHP_INT_MAX : max($t, $premiumAt, $active['visible_at_ms'] ?? $active['starts_at_ms']);
                $boundary = min($now, $end, $interrupt);
                self::syncLanes($scene, $boundary);
                self::applyInventory($scene, $active, $boundary);
                $t = $boundary;
                if ($end <= $t) {
                    $scene['last_finished_at_ms'] = $end;
                    $scene['active'] = null;
                    self::scheduleParty($scene, $active, $end);
                    $scene['revision']++;
                } elseif ($interrupt <= $t) {
                    $scene['suspended'] = $active + ['paused_at_ms' => $t];
                    $scene['active'] = null;
                    $scene['revision']++;
                } else {
                    break;
                }
            }

            if ($premiumIndex !== null && $premiumAt <= $t) {
                self::start($scene, $premiumIndex, $t, $now);
                continue;
            }

            if ($scene['suspended'] !== null) {
                $resume = $scene['suspended'];
                $delay = $t - $resume['paused_at_ms'];
                $resume['starts_at_ms'] += $delay;
                $resume['ends_at_ms'] += $delay;
                if (isset($resume['visible_at_ms'])) {
                    $resume['visible_at_ms'] += $delay;
                }
                unset($resume['paused_at_ms']);
                $scene['active'] = $resume;
                $scene['suspended'] = null;
                $scene['revision']++;
                continue;
            }

            // Unfreeze at the actual end boundary, not the worker wake-up.
            self::syncLanes($scene, $t);
            if ($scene['party_pending'] !== null) {
                $party = $scene['party_pending'];
                $scene['party_pending'] = null;
                $lead = $party['lead_ms'] ?? 0;
                unset($party['lead_ms']);
                $start = $lead > 0 ? max($t, $now) + $lead : $t;
                $scene['active'] = $party + ['starts_at_ms' => $start, 'ends_at_ms' => $start + $party['duration_ms']];
                $scene['party_played'] = true;
                $scene['revision']++;
                continue;
            }
            $nextAt = $premiumAt;
            foreach ($scene['pending'] as $index => $entry) {
                if ($entry['kind'] === 'avalanche') {
                    continue;
                }
                $ready = self::readyAt($entry);
                if ($ready <= $t) {
                    self::start($scene, $index, $t, $now);
                    continue 2;
                }
                $nextAt = min($nextAt, $ready);
            }
            if ($t === $now || $nextAt > $now) {
                break;
            }
            $t = max($t, $nextAt);
        }
        self::syncLanes($scene, $now);
        $scene['stage_clock_ms'] = $now;
    }

    private static function scheduleParty(array &$scene, array $finished, int $now): void
    {
        $inventory = $scene['inventory'];
        if ($scene['party_played'] || $scene['party_pending'] !== null
            || ! $inventory['hat_stolen'] || ! $inventory['donut_stolen']
            || count($inventory['stolen_presents']) !== 6
            || count($inventory['stolen_gold_ornaments']) !== count(self::GOLD_BALLS)
            || count($inventory['stolen_red_ornaments']) !== count(self::RED_BALLS)) {
            return;
        }
        // Reuse the completed presentation's ID, not a new paid event.
        $scene['party_pending'] = [
            'id' => $finished['id'], 'kind' => 'loot_party', 'requested_at_ms' => $now,
            'duration_ms' => 18_000, 'sender' => 'Mundo Azul',
            'lead_ms' => isset($finished['visible_at_ms']) ? WorldRules::PRESENTATION_DELAY_MS : 0,
        ];
        $scene['revision']++;
    }

    private static function avalancheLoot(array $inventory, array $reservedRed = []): array
    {
        // Deterministic web route: six boxes, then gold, then remaining red.
        // One object per paid Avalanche; never select already stolen objects.
        foreach ([
            ['present', range(0, 5), 'stolen_presents'],
            ['gold', self::GOLD_BALLS, 'stolen_gold_ornaments'],
            ['red', self::RED_BALLS, 'stolen_red_ornaments'],
        ] as [$kind, $ids, $key]) {
            foreach ($ids as $id) {
                if (! in_array($id, $inventory[$key], true) && ($kind !== 'red' || ! in_array($id, $reservedRed, true))) {
                    return ['kind' => $kind, 'id' => $id];
                }
            }
        }

        return ['kind' => 'angry', 'id' => null];
    }

    private static function applyInventory(array &$scene, array $active, int $now): void
    {
        if ($now < ($active['visible_at_ms'] ?? $active['starts_at_ms'])) {
            return;
        }
        $elapsed = $now - $active['starts_at_ms'];
        $before = $scene['inventory'];
        $inventory = &$scene['inventory'];
        if ($active['kind'] === 'saci_mischief') {
            if ($elapsed >= 3800) {
                $inventory['hat_stolen'] = true;
            }
            $route = $active['route'] ?? [];
            $n = count($route);
            foreach ($route as $index => $id) {
                $start = 5000 + intdiv(15000 * $index, $n);
                $end = 5000 + intdiv(15000 * ($index + 1), $n);
                $grab = $start + intdiv(($end - $start) * 65 + 99, 100);
                if ($elapsed >= $grab && ! in_array($id, $inventory['stolen_red_ornaments'], true)) {
                    $inventory['stolen_red_ornaments'][] = $id;
                }
            }
        } elseif ($active['kind'] === 'saci_duel') {
            // The donut is the prize irrespective of the winner. The hat
            // remains in the tree; a duel does not compress the boxes.
            if ($elapsed >= 4000) {
                $inventory['donut_stolen'] = true;
            }
        } elseif ($active['kind'] === 'donut') {
            if ($elapsed >= 4000) {
                $inventory['donut_stolen'] = true;
            }
            if ($elapsed >= 6900) {
                $inventory['donut_impact_at_ms'] ??= $active['starts_at_ms'] + 6900;
            }
        }
        if ($active['kind'] === 'avalanche' && $elapsed >= self::AVALANCHE_CAPTURE_MS) {
            $loot = $active['loot'];
            $key = match ($loot['kind']) {
                'present' => 'stolen_presents',
                'gold' => 'stolen_gold_ornaments',
                'red' => 'stolen_red_ornaments',
                default => null,
            };
            if ($key !== null && ! in_array($loot['id'], $inventory[$key], true)) {
                $inventory[$key][] = $loot['id'];
            }
        }
        if ($before !== $inventory) {
            $scene['revision']++;
        }
    }

    public static function observeWinter(array &$scene, array $tree, int $now): void
    {
        // Same full-winter predicate as game-core, not merely snowfall.
        $complete = $tree['lit'] === 0
            && $tree['snow'] >= 0.985
            && max(0, $tree['protection_until_ms'] - $now) < 1000
            && $now - $tree['last_gift_ms'] > 3000;
        foreach ($tree['lamps'] as $lamp) {
            if ($lamp['until_ms'] > $now) {
                $complete = false;
                break;
            }
        }
        if (! $complete) {
            $scene['winter_complete'] = false;

            return;
        }
        $beforeCapybara = $scene['capybara'];
        SharedCapybara::observeWinter($scene['capybara']);
        if ($beforeCapybara !== $scene['capybara']) {
            $scene['revision']++;
        }
        if ($scene['winter_complete']) {
            return;
        }
        $scene['winter_complete'] = true;
        $scene['winter_cycle']++;
        $scene['inventory'] = self::initialInventory();
        $scene['last_fairy_at_ms'] = null;
        $scene['party_played'] = false;
        $scene['party_pending'] = null;
        SharedFairies::observeWinter($scene['fairies']);
        // Native thefts are reset when winter completes. Do not let an old
        // queued heist steal from a new cycle without a new paid request.
        $scene['pending'] = array_values(array_filter($scene['pending'],
            fn ($entry) => ! in_array($entry['kind'], [...self::ONCE, ...self::JOINT, 'loot_party', 'nana_hug', 'nana_hug_five'], true)));
        if (in_array($scene['suspended']['kind'] ?? null, [...self::ONCE, ...self::JOINT, 'loot_party', 'nana_hug', 'nana_hug_five'], true)) {
            $scene['suspended'] = null;
        }
        if (($scene['active']['kind'] ?? null) === 'avalanche') {
            // A rare complete winter during a long backlog must not reapply
            // the old cycle's reserved loot. Keep the paid visual running.
            $scene['active']['loot'] = ['kind' => 'angry', 'id' => null];
        }
        if (in_array($scene['active']['kind'] ?? null, [...self::ONCE, ...self::JOINT, 'loot_party', 'nana_hug', 'nana_hug_five'], true)) {
            $scene['active'] = null;
            $scene['last_finished_at_ms'] = $now;
        }
        $scene['revision']++;
        self::advance($scene, $now);
    }

    public static function observeAmbient(array &$scene, array $tree, int $now, int $chance, int $santaCooldown, int $lead = 0, bool $treeBusy = false): void
    {
        $before = SharedAmbient::publicState($scene['ambient']);
        $mainBusy = $scene['active'] !== null || $scene['suspended'] !== null
            || $scene['pending'] !== [] || $scene['party_pending'] !== null;
        $capy = $scene['capybara'];
        $age = $capy['started_at_ms'] === null ? -1 : self::laneNow($scene, $now) - $capy['started_at_ms'];
        $capySleeping = $capy['female_at_ms'] === null && $age >= SharedCapybara::SLEEP_START
            && $age + 20_000 < SharedCapybara::SLEEP_END;
        $fairyBusy = $scene['fairies']['flights'] !== [] || $scene['fairies']['pending'] !== [];
        $danceBusy = $scene['fairies']['dance'] !== null || $scene['fairies']['dance_pending'] !== [];
        $capyBusy = $capy['started_at_ms'] !== null;
        $busy = $treeBusy || $mainBusy || $capyBusy || $fairyBusy || $danceBusy;
        $beforeAvatar = SharedAvatar::publicState($scene['avatar']);
        SharedAmbient::advance($scene['ambient'], $tree, $busy || $scene['avatar']['active'] !== null, $now, $chance, $santaCooldown, $lead);
        $warm = $scene['avatar']['cold'] ? $tree['snow'] <= 0.45 : $tree['snow'] < 0.65;
        $compatibleCapy = $warm && $capySleeping && ! $fairyBusy && ! $danceBusy;
        $compatibleFairies = $warm && ! $capyBusy && ! $danceBusy;
        $avatarBusy = $treeBusy || $mainBusy || $scene['ambient']['active'] !== null || $danceBusy
            || ($capyBusy && ! $compatibleCapy) || ($fairyBusy && ! $compatibleFairies);
        SharedAvatar::advance($scene['avatar'], $tree, $avatarBusy, $now, $compatibleCapy, $lead);
        if ($beforeAvatar !== SharedAvatar::publicState($scene['avatar'])) {
            $scene['revision']++;
        }
        if ($before !== SharedAmbient::publicState($scene['ambient'])) {
            $scene['revision']++;
        }
    }

    public static function resetSnowmanForGift(array &$scene, int $now): ?int
    {
        $before = SharedAvatar::publicState($scene['avatar']);
        $hold = SharedAvatar::holdForGift($scene['avatar'], $now);
        if ($hold === null) {
            SharedAvatar::resetForGift($scene['avatar'], $now);
        }
        if ($before !== SharedAvatar::publicState($scene['avatar'])) {
            $scene['revision']++;
        }

        return $hold;
    }

    public static function finishAvatarHold(array &$scene, int $now): void
    {
        $before = SharedAvatar::publicState($scene['avatar']);
        SharedAvatar::finishGiftHold($scene['avatar'], $now);
        if ($before !== SharedAvatar::publicState($scene['avatar'])) {
            $scene['revision']++;
        }
    }

    public static function publicState(array $scene): array
    {
        return [
            'schema' => 13,
            'avatar' => SharedAvatar::publicState($scene['avatar']),
            'ambient' => SharedAmbient::publicState($scene['ambient']),
            'lane_clock' => [
                'pause_total_ms' => $scene['lane_pause_total_ms'],
                'paused_at_ms' => $scene['lane_paused_at_ms'],
            ],
            'revision' => $scene['revision'],
            'managed_gifts' => [...array_keys(self::DURATIONS), SharedCapybara::GIFT, SharedFairies::GIFT],
            'active' => $scene['active'],
            'suspended' => $scene['suspended'],
            'pending' => $scene['pending'],
            'winter_cycle' => $scene['winter_cycle'],
            'inventory' => $scene['inventory'],
            'capybara' => SharedCapybara::publicState($scene['capybara']),
            'fairies' => SharedFairies::publicState($scene['fairies']),
            'blocked_gifts' => array_values(array_filter(self::ONCE, fn ($id) => self::blocked($scene, $id))),
        ];
    }
}
