<?php

namespace App\Services\Christmas;

/**
 * Authoritative world reducer. All clocks are Unix milliseconds.
 * The render_state layout is the ChristmasTree serde contract of game-core.
 * Only the server calls these rules; the browser receives a read-only copy.
 */
final class WorldRules
{
    public const CAPACITY = 195;

    public const PRESENTATION_DELAY_MS = 5_000;

    private const MAX_PENDING_VISUALS = 64;

    public function initial(int $now): array
    {
        return [
            'tree' => [
                'lit' => 0, 'capacity' => self::CAPACITY, 'received' => 0, 'gift_events' => 0,
                'snow' => 1.0, 'health' => 0.06, 'last_gift_ms' => $now,
                'protection_until_ms' => 0,
                'lamps' => array_fill(0, self::CAPACITY, ['visible_at_ms' => 0, 'until_ms' => 0]),
                'next_reveal_ms' => 0, 'last_tick_ms' => $now,
                'combo_count' => 0, 'last_combo_ms' => 0, 'clear_snow_until_ms' => 0,
            ],
            'friendship_ready_at_ms' => 0,
            'effects' => [],
            'events' => [],
            'pending_visuals' => [],
            'tree_effects' => SharedTreeEffects::initial(),
            'scene' => SharedSceneDirector::initial(),
        ];
    }

    public function load(?string $json, int $now): array
    {
        if ($json === null) {
            return $this->initial($now);
        }

        $world = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        // Preserve worlds created by the former Rust HTTP service.
        $tree = &$world['tree'];
        $tree['combo_count'] ??= $tree['rose_chain'] ?? 0;
        $tree['last_combo_ms'] ??= $tree['last_rose_ms'] ?? 0;
        unset($tree['rose_chain'], $tree['last_rose_ms']);
        $world['events'] ??= [];
        $world['pending_visuals'] ??= [];
        $world['tree_effects'] ??= SharedTreeEffects::initial($tree['lit'] === $tree['capacity']);
        $world['friendship_ready_at_ms'] ??= 0;
        $world['scene'] = SharedSceneDirector::normalize($world['scene'] ?? []);
        $beforeAvatar = SharedAvatar::publicState($world['scene']['avatar']);
        SharedAvatar::normalize($world['scene']['avatar'], $tree, $now);
        if ($beforeAvatar !== SharedAvatar::publicState($world['scene']['avatar'])) {
            $world['scene']['revision']++;
        }

        // Normalize commerce IDs without replaying rewards or modifying deadlines.
        $effects = [];
        foreach ($world['effects'] ?? [] as $id => $until) {
            $canonical = $this->canonicalGiftId($id);
            $effects[$canonical] = max($effects[$canonical] ?? 0, $until);
        }
        $world['effects'] = $effects;
        foreach ($world['events'] as &$event) {
            $legacy = $event['gift_id'];
            $event['gift_id'] = $this->canonicalGiftId($legacy);
            if ($event['gift_id'] === 'friendship_bond') {
                $world['friendship_ready_at_ms'] = max($world['friendship_ready_at_ms'], $event['at_ms'] + 3_600_000);
            }
            // Preserve the renderer ID, including historical events without an effect field.
            $event['effect'] ??= config('christmas.effect_ids.'.$event['gift_id'], $legacy);
        }
        unset($event);

        // Correct legacy accumulated Luz display timers, without modifying lamp rewards.
        if (isset($world['effects']['light_flash'])) {
            $lifetime = (int) config('christmas.catalog.light_flash.2') * 1000;
            $lastLightAt = null;
            foreach ($world['events'] as $event) {
                if ($event['gift_id'] === 'light_flash') {
                    $lastLightAt = max($lastLightAt ?? 0, $event['at_ms']);
                }
            }
            $world['effects']['light_flash'] = min(
                $world['effects']['light_flash'],
                ($lastLightAt ?? $now) + $lifetime,
            );
        }

        return $world;
    }

    public function canonicalGiftId(string $id): string
    {
        // Exact allow-list lookup: dots in untrusted IDs cannot traverse config.
        return config('christmas.gift_aliases', [])[$id] ?? $id;
    }

    public function catalog(): array
    {
        $items = [];
        foreach (config('christmas.catalog') as $id => $rule) {
            $available = $this->available($id);
            $items[] = [
                'id' => $id, 'price' => $available ? $rule[0] : null, 'lights' => $rule[1], 'seconds' => $rule[2],
                'available' => $available,
                'emoji' => config('christmas.emojis.'.$id),
            ];
        }

        return $items;
    }

    public function available(string $id): bool
    {
        $id = $this->canonicalGiftId($id);

        return array_key_exists($id, config('christmas.catalog'))
            && ! in_array($id, config('christmas.pending_gifts', []), true);
    }

    public function advance(array &$world, int $now): void
    {
        $tree = &$world['tree'];
        $now = max($now, $tree['last_tick_ms']);
        $boundaries = [
            $tree['protection_until_ms'], $tree['clear_snow_until_ms'],
            $tree['last_gift_ms'] + 120000, $tree['last_gift_ms'] + 600000,
        ];
        $settled = max($tree['protection_until_ms'], $tree['clear_snow_until_ms'], $tree['last_gift_ms']);
        foreach ($tree['lamps'] as $lamp) {
            $boundaries[] = $lamp['visible_at_ms'];
            $boundaries[] = $lamp['until_ms'];
            $settled = max($settled, $lamp['until_ms']);
        }
        $settled += 600000;
        $boundaries[] = min($now, $settled);
        $boundaries = array_unique(array_filter($boundaries, fn ($t) => $t > $tree['last_tick_ms'] && $t <= $now));
        sort($boundaries, SORT_NUMERIC);
        foreach ($boundaries as $boundary) {
            while ($tree['last_tick_ms'] < $boundary) {
                $this->tick($tree, min($boundary, $tree['last_tick_ms'] + 30000));
            }
        }
        if ($tree['last_tick_ms'] < $now) {
            $this->tick($tree, $now);
        }
        $this->normalizeExpiredLamps($tree, $now);
        $world['effects'] = array_filter($world['effects'], fn ($until) => $until > $now);
        if (SharedSceneDirector::enabled()) {
            SharedSceneDirector::finishAvatarHold($world['scene'], $now);
        }
        $this->releasePresentations($world, $now);
        if (! SharedSceneDirector::enabled() || ($world['scene']['avatar']['gift_hold_until_ms'] ?? 0) <= $now) {
            SharedTreeEffects::observe($world['tree_effects'], $tree, $now, SharedSceneDirector::enabled() ? self::PRESENTATION_DELAY_MS : 0);
        }
        if (SharedSceneDirector::enabled()) {
            SharedSceneDirector::advance($world['scene'], $now);
            SharedSceneDirector::observeWinter($world['scene'], $tree, $now);
            $this->observeAmbient($world, $now);
        }
    }

    private function tick(array &$tree, int $now): void
    {
        $elapsed = max(0, $now - $tree['last_tick_ms']) / 1000;
        $tree['last_tick_ms'] = $now;
        $this->refreshLights($tree, $now);
        $awaiting = false;
        foreach ($tree['lamps'] as $lamp) {
            if ($lamp['until_ms'] > $now && $lamp['visible_at_ms'] > $now) {
                $awaiting = true;
                break;
            }
        }
        $dark = $tree['lit'] === 0 && ! $awaiting;
        $protected = $now < max($tree['protection_until_ms'], $tree['clear_snow_until_ms']);
        $idle = max(0, $now - $tree['last_gift_ms']);
        $target = $dark ? 1.0 : ($protected ? 0.0 : $this->clamp(($idle - 120000) / 480000));
        $speed = $dark && $tree['snow'] < $target ? 0.90 : ($tree['snow'] > $target ? 0.34 : 0.09);
        $step = min(1.0, $speed * $elapsed);
        $tree['snow'] += max(-$step, min($step, $target - $tree['snow']));
        if ($tree['snow'] > 0.28) {
            $tree['health'] = $this->clamp($tree['health'] - $elapsed * ($tree['snow'] - 0.28) * 0.025);
        } elseif ($protected) {
            $tree['health'] = $this->clamp($tree['health'] + $elapsed * 0.008);
        }
    }

    public function acceptsPresentation(array $world, string $id, int $quantity): bool
    {
        $pending = $world['pending_visuals'] ?? [];
        if (count($pending) >= self::MAX_PENDING_VISUALS) {
            return false;
        }
        if (! SharedSceneDirector::enabled()) {
            return true;
        }

        // Reserve capacity for both delayed and already queued presentations.
        $scene = $world['scene'];
        $stageUnits = count($scene['pending']);
        $fairyUnits = count($scene['fairies']['pending']) + count($scene['fairies']['dance_pending']);
        foreach ([...$pending, ['gift_id' => $id, 'quantity' => $quantity]] as $entry) {
            $gift = $entry['gift_id'];
            if (isset(SharedSceneDirector::DURATIONS[$gift])) {
                $stageUnits += in_array($gift, ['saci_mischief', 'donut'], true) ? 1 : $entry['quantity'];
            } elseif ($gift === SharedFairies::GIFT) {
                $fairyUnits += min($entry['quantity'], 9);
            }
        }

        return $stageUnits <= SharedSceneDirector::MAX_PENDING
            && $fairyUnits <= SharedFairies::MAX_PENDING;
    }

    public function gift(array &$world, string $id, int $now, int $version, ?string $sender = null, int $quantity = 1, bool $deferPresentation = false): void
    {
        $id = $this->canonicalGiftId($id);
        $hold = null;
        if ($quantity > 0 && SharedSceneDirector::enabled()) {
            // Do not interrupt a visible walk or chase with a paid presentation.
            $hold = SharedSceneDirector::resetSnowmanForGift($world['scene'], $now);
        }
        for ($i = 0; $i < $quantity; $i++) {
            $this->reward($world, $id, $now, $hold);
        }
        if ($id === 'friendship_bond') {
            $world['friendship_ready_at_ms'] = $now + 3_600_000;
        }
        // One visual dispatch per selected gift, preserving the original batch semantics.
        $event = [
            'version' => $version,
            'gift_id' => $id,
            'effect' => config('christmas.effect_ids.'.$id, $id),
            'at_ms' => $now,
            'sender' => $sender,
            'quantity' => $quantity,
        ];
        // Web presentations are committed now with a signed future start.
        // Legacy checkpoints retain their old delayed-dispatch contract.
        $announce = $deferPresentation && SharedSceneDirector::enabled();
        if ($hold !== null) {
            // Keep the purchase/reward committed now, but reserve its visual
            // request until the visitor leaves. The normal lead starts then.
            $world['pending_visuals'][] = $event + ['visual_at_ms' => $hold, 'avatar_hold' => true];
        } elseif ($deferPresentation && ! $announce) {
            $world['pending_visuals'] ??= [];
            $last = end($world['pending_visuals']);
            $event['visual_at_ms'] = max($now + self::PRESENTATION_DELAY_MS, $last['visual_at_ms'] ?? 0);
            $world['pending_visuals'][] = $event;
        }
        $world['events'][] = $event;
        $world['events'] = array_slice($world['events'], -64);
        if ($hold === null && (! $deferPresentation || $announce)) {
            $lead = $announce ? self::PRESENTATION_DELAY_MS : 0;
            $this->dispatchPresentation($world, $event, $now, $lead);
            SharedTreeEffects::observe($world['tree_effects'], $world['tree'], $now, $lead);
            if (SharedSceneDirector::enabled()) {
                $this->observeAmbient($world, $now);
            }
        }
    }

    private function releasePresentations(array &$world, int $now): void
    {
        $world['pending_visuals'] ??= [];
        while ($world['pending_visuals'] !== [] && $world['pending_visuals'][0]['visual_at_ms'] <= $now) {
            $event = array_shift($world['pending_visuals']);
            if ($event['avatar_hold'] ?? false) {
                $this->dispatchPresentation($world, $event, $now, self::PRESENTATION_DELAY_MS);
            } else {
                $this->dispatchPresentation($world, $event, $event['visual_at_ms']);
            }
        }
    }

    private function dispatchPresentation(array &$world, array $event, int $now, int $lead = 0): void
    {
        SharedTreeEffects::gift($world['tree_effects'], $event['gift_id'], $event['quantity'], $now, $lead);
        if (! SharedSceneDirector::enabled()) {
            return;
        }

        $id = $event['gift_id'];
        SharedSceneDirector::enqueue($world['scene'], $id, $event['version'], $now, $event['sender'], $event['quantity'], $lead);
    }

    private function observeAmbient(array &$world, int $now): void
    {
        SharedSceneDirector::observeAmbient($world['scene'], $world['tree'], $now,
            (int) config('christmas.ambient_chance_per_mille', 130),
            (int) config('christmas.santa_cooldown_ms', 300_000), self::PRESENTATION_DELAY_MS,
            $world['pending_visuals'] !== [] || $world['tree_effects']['active'] !== null || $world['tree_effects']['pending'] !== []);
    }

    private function reward(array &$world, string $id, int $now, ?int $hold = null): void
    {
        [, $amount, $seconds, $snow, $health, $shield, $step] = config('christmas.catalog.'.$id);
        $tree = &$world['tree'];
        $now = max($now, $tree['last_tick_ms']);
        $tree['received']++;
        $tree['gift_events']++;
        $tree['last_gift_ms'] = $now;
        $lifetime = $seconds * 1000;
        $deadline = $now + $lifetime;
        if ($shield) {
            $current = max($tree['protection_until_ms'], $now);
            $deadline = $current + $lifetime;
            $limit = (int) config('christmas.max_protection_seconds', 86400);
            if ($limit > 0) {
                // Never shorten protection already purchased, even above the new ceiling.
                $deadline = max($current, min($deadline, $now + $limit * 1000));
            }
            $tree['protection_until_ms'] = $deadline;
            $tree['clear_snow_until_ms'] = max($tree['clear_snow_until_ms'], $deadline);
        }
        $added = 0;
        $revealFrom = max($now, $hold ?? $now);
        $initial = min(max($tree['next_reveal_ms'], $revealFrom), $revealFrom + 2400);
        $last = $initial;
        foreach ($tree['lamps'] as $index => &$lamp) {
            if ($added >= $amount) {
                break;
            }
            if ($lamp['until_ms'] <= $now) {
                $last = $initial + $added * $step;
                $lamp['visible_at_ms'] = $last;
                $lamp['until_ms'] = max($deadline, $last + $lifetime) + ($shield ? $index * 90 : 0);
                $added++;
            }
        }
        unset($lamp);
        $tree['next_reveal_ms'] = $last + $step;
        if ($shield) {
            foreach ($tree['lamps'] as $index => &$lamp) {
                if ($lamp['until_ms'] > $now) {
                    $lamp['until_ms'] = max($lamp['until_ms'], $deadline + $index * 90);
                }
            }
            unset($lamp);
        } elseif ($added < $amount) {
            $order = array_keys($tree['lamps']);
            usort($order, fn ($a, $b) => $tree['lamps'][$a]['until_ms'] <=> $tree['lamps'][$b]['until_ms']);
            foreach (array_slice($order, 0, $amount - $added) as $index) {
                $tree['lamps'][$index]['until_ms'] = max($tree['lamps'][$index]['until_ms'], $deadline);
            }
        }
        $tree['snow'] = $this->clamp($tree['snow'] - $snow);
        $tree['health'] = $this->clamp($tree['health'] + $health);
        $this->refreshLights($tree, $now);
        // Luz lamps are lit concurrently; refresh the display timer instead
        // of summing the duration of every unit purchased.
        $world['effects'][$id] = $id === 'light_flash'
            ? $now + $lifetime
            : max($world['effects'][$id] ?? 0, $now) + $lifetime;
    }

    private function normalizeExpiredLamps(array &$tree, int $now): void
    {
        foreach ($tree['lamps'] as &$lamp) {
            if ($lamp['until_ms'] <= $now) {
                $lamp = ['visible_at_ms' => 0, 'until_ms' => 0];
            }
        }
        unset($lamp);

        foreach (['protection_until_ms', 'clear_snow_until_ms', 'next_reveal_ms'] as $key) {
            if ($tree[$key] <= $now) {
                $tree[$key] = 0;
            }
        }
        $this->refreshLights($tree, $now);
    }

    private function refreshLights(array &$tree, int $now): void
    {
        $tree['lit'] = count(array_filter($tree['lamps'], fn ($lamp) => $lamp['visible_at_ms'] <= $now && $lamp['until_ms'] > $now));
    }

    private function clamp(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }

    public function snapshot(array $world, int $version): array
    {
        $tree = $world['tree'];
        // The WASM advances its replay cursor to snapshot.version. Do not
        // publish a version whose presentation is still waiting.
        $firstPending = $world['pending_visuals'][0] ?? null;
        if ($firstPending !== null && ! SharedSceneDirector::enabled()) {
            $version = min($version, $firstPending['version'] - $firstPending['quantity']);
        }
        $events = [];
        foreach ($world['events'] as $event) {
            if ($event['version'] > $version || ($event['visual_at_ms'] ?? 0) > $tree['last_tick_ms']) {
                continue;
            }
            $event['at_ms'] = $event['visual_at_ms'] ?? $event['at_ms'];
            unset($event['visual_at_ms']);
            $events[] = $event;
        }

        return [
            'version' => $version,
            'view' => [
                'server_time_ms' => $tree['last_tick_ms'], 'render_state' => $tree,
                'lights' => $tree['lit'], 'health' => $tree['health'], 'snow' => $tree['snow'],
                'protection_until_ms' => $tree['protection_until_ms'],
                'lamps' => array_map(fn ($lamp) => [$lamp['visible_at_ms'], $lamp['until_ms']], $tree['lamps']),
                'effects' => (object) $world['effects'],
                'tree_effects' => SharedTreeEffects::publicState($world['tree_effects']),
                'events' => $events,
                'friendship_ready_at_ms' => $world['friendship_ready_at_ms'],
                'scene' => SharedSceneDirector::enabled() ? SharedSceneDirector::publicState($world['scene']) : null,
            ],
            'catalog' => $this->catalog(),
        ];
    }
}
