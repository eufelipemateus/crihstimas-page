<?php

namespace App\Services\Christmas;

/** Web-only visit clock. Sleeping capybara uses a separate timeline lane. */
final class SharedCapybara
{
    public const GIFT = 'happy_capybara';
    public const SLEEP_START = 8_900;
    public const SLEEP_END = 308_900;
    public const MALE_DURATION = 317_800;
    public const FEMALE_DURATION = 25_000;
    public const COMBO = 20;

    public static function initial(): array
    {
        return [
            'started_at_ms' => null,
            'female_at_ms' => null,
            'female_sender' => null,
            'locked' => false,
            'streak_sender' => null,
            'streak_count' => 0,
        ];
    }

    public static function advance(array &$state, int $now): void
    {
        $start = $state['started_at_ms'];
        if ($start === null) {
            return;
        }
        $female = $state['female_at_ms'];
        $end = $female === null ? $start + self::MALE_DURATION : $female + self::FEMALE_DURATION;
        if ($now >= $end) {
            $state = self::initial();
            $state['locked'] = true;

            return;
        }
        if ($female !== null || $now - $start >= self::SLEEP_END) {
            $state['streak_sender'] = null;
            $state['streak_count'] = 0;
        }
    }

    public static function gift(array &$state, string $gift, int $now, ?string $sender, int $lead = 0): void
    {
        self::advance($state, $now);
        if ($state['started_at_ms'] === null) {
            if ($gift === self::GIFT && ! $state['locked']) {
                $state['started_at_ms'] = $now + $lead;
                $state['locked'] = true;
            }

            return;
        }
        $age = $now - $state['started_at_ms'];
        if ($state['female_at_ms'] !== null || $age < self::SLEEP_START || $age >= self::SLEEP_END) {
            return;
        }
        if ($gift !== self::GIFT || $sender === null) {
            $state['streak_sender'] = null;
            $state['streak_count'] = 0;

            return;
        }
        if ($state['streak_sender'] !== $sender) {
            $state['streak_sender'] = $sender;
            $state['streak_count'] = 0;
        }
        $state['streak_count']++;
        if ($state['streak_count'] === self::COMBO) {
            $state['female_at_ms'] = min($now + $lead, $state['started_at_ms'] + self::SLEEP_END - 1);
            $state['female_sender'] = $sender;
            $state['streak_sender'] = null;
            $state['streak_count'] = 0;
        }
    }

    public static function observeWinter(array &$state): void
    {
        if ($state['started_at_ms'] === null) {
            $state = self::initial();
        }
    }

    public static function publicState(array $state): array
    {
        unset($state['streak_sender']);

        return $state;
    }
}
