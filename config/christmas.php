<?php

return [
    'livepix_tiers' => [1 => 'light_flash', 2 => 'friendship_bond', 3 => 'golden_treasure', 4 => 'christmas_tree', 5 => 'happy_capybara', 6 => 'reindeer', 7 => 'avalanche'],
    'enabled' => env('CHRISTMAS_ENABLED', false),

    'mode_test' => env('MODE_TEST', true),
    // Opt-in pilot: solo Nana, Reindeer, Saci and Donut with shared heist inventory.
    'shared_director_worker_enabled' => env('CHRISTMAS_SHARED_DIRECTOR_WORKER_ENABLED', false),
    'shared_director_shadow_enabled' => env('CHRISTMAS_SHARED_DIRECTOR_SHADOW_ENABLED', false),
    'director_worker_binary' => env('CHRISTMAS_DIRECTOR_WORKER_BINARY'),
    'shared_scene_equivalence_verified' => env('CHRISTMAS_SHARED_SCENE_EQUIVALENCE_VERIFIED', false),
    'shared_scene_enabled' => env('CHRISTMAS_SHARED_SCENE_ENABLED', false),
    // Physical synchronization stays disabled until the Rust/WASM parity
    // matrix and recovery tests are green in the deployment environment.
    'shared_physics_enabled' => env('CHRISTMAS_SHARED_PHYSICS_ENABLED', false),
    'physics_worker_binary' => env('CHRISTMAS_PHYSICS_WORKER_BINARY'),
    'physics_checkpoint_interval' => max(1, (int) env('CHRISTMAS_PHYSICS_CHECKPOINT_INTERVAL', 30)),
    // Shared rare scenery; native defaults are 13% per check and 300s Santa cooldown.
    'ambient_chance_per_mille' => (int) env('CHRISTMAS_AMBIENT_CHANCE_PER_MILLE', 130),
    'santa_cooldown_ms' => (int) env('CHRISTMAS_SANTA_COOLDOWN_MS', 300000),
    // A local PHP development server may have just one request worker.
    'stream_seconds' => (int) env('CHRISTMAS_SSE_SECONDS', env('APP_ENV') === 'local' ? 0 : 15),
    // Roll out only after the scheduler and christmas-scenes Horizon worker are running.
    'central_snapshot_enabled' => env('CHRISTMAS_CENTRAL_SNAPSHOT_ENABLED', false),
    'sse_heartbeat_seconds' => (int) env('CHRISTMAS_SSE_HEARTBEAT_SECONDS', 15),
    'sse_retry_ms' => (int) env('CHRISTMAS_SSE_RETRY_MS', 3000),
    'snapshot_max_age_seconds' => (int) env('CHRISTMAS_SNAPSHOT_MAX_AGE_SECONDS', 10),
    'cache_seconds' => 2,
    // Ceiling for newly accumulated protection; 0 keeps unlimited stacking.
    // Existing deadlines and individual gift lifetimes are never shortened.
    'max_protection_seconds' => max(0, (int) env('CHRISTMAS_MAX_PROTECTION_SECONDS', 86400)),
    'signing_seed' => env('CHRISTMAS_SIGNING_SEED'),
    'signing_seed_file' => env('CHRISTMAS_SIGNING_SEED_FILE', storage_path('app/private/christmas-signing.seed')),
    'allow_insecure_http' => env('CHRISTMAS_ALLOW_INSECURE_HTTP', false),
    // Keep the eight Mundo Azul gifts and their rewards, but do not sell an
    // animation until its own Bevy implementation has been released.
    'pending_gifts' => [
        'butterfly', 'heart', 'sun', 'capybara', 'fairy', 'aurora', 'dragon', 'tree',
    ],
    // Legacy commerce IDs remain accepted for historical transactions and old clients.
    'gift_aliases' => [
        'rose' => 'light_flash',
        'heart_me' => 'friendship_bond',
        'money_gun' => 'golden_treasure',
        'mini_lion' => 'wild_guardian',
        'interstellar' => 'cosmic_portal',
        'galaxy' => 'reindeer',
        'perfume' => 'fairy_dust',
        'paper_crane' => 'saci_mischief',
        'capybara_original' => 'happy_capybara',
        'premium' => 'avalanche',
        'supreme_crystal' => 'avalanche',
    ],
    // Keep existing renderer IDs during rolling WASM deployments (two capybaras).
    'effect_ids' => [
        'light_flash' => 'rose',
        'friendship_bond' => 'heart_me',
        'golden_treasure' => 'money_gun',
        'wild_guardian' => 'mini_lion',
        'cosmic_portal' => 'interstellar',
        'reindeer' => 'galaxy',
        'fairy_dust' => 'perfume',
        'saci_mischief' => 'paper_crane',
        'happy_capybara' => 'capybara',
        'avalanche' => 'premium',
    ],
    'emojis' => [
        'butterfly' => '🦋',
        'heart' => '💙',
        'sun' => '☀️',
        'capybara' => '🐾',
        'fairy' => '🧚',
        'aurora' => '🌌',
        'dragon' => '🐉',
        'tree' => '🎄',
        'christmas_tree' => '🎄',
        'donut' => '🍩',
        'nana' => '🎨',
        'neymar' => '⚽',
        'light_flash' => '💡',
        'friendship_bond' => '💌',
        'golden_treasure' => '🪙',
        'wild_guardian' => '🐯',
        'cosmic_portal' => '🪐',
        'reindeer' => '🦌',
        'fairy_dust' => '🌸',
        'saci_mischief' => '🪶',
        'happy_capybara' => '🦫',
        'avalanche' => '🌨️',
    ],
    'catalog' => [
        // id => [price, lights, seconds, snow reduction, health gain, shield, reveal step, combo]
        'butterfly' => [1, 1, 120, 0.055, 0.008, false, 80, true],
        'heart' => [5, 5, 300, 0.100, 0.027, false, 45, false],
        'sun' => [15, 15, 900, 0.950, 0.600, true, 7, false],
        'capybara' => [30, 30, 1800, 0.950, 0.600, true, 7, false],
        'fairy' => [50, 65, 3600, 0.800, 0.250, true, 7, false],
        'aurora' => [100, 98, 7200, 1.000, 0.650, true, 7, false],
        'dragon' => [250, 156, 21600, 1.000, 0.750, true, 7, false],
        'tree' => [500, 195, 86400, 1.000, 1.000, true, 7, false],
        // Approved Mundo Azul prices: Rose/Lion anchors (1 / 50,000); Nana is fixed at 20.
        'light_flash' => [1500, 1, 120, 0.055, 0.008, false, 80, false],
        'friendship_bond' => [2500, 5, 300, 0.1, 0.027, false, 45, false],
        'golden_treasure' => [5000, 65, 3600, 0.8, 0.25, true, 7, false],
        'christmas_tree' => [10000, 98, 7200, 1, 0.65, true, 7, false],
        'wild_guardian' => [8_333, 156, 21600, 1, 0.75, true, 7, false],
        'cosmic_portal' => [16_667, 195, 86400, 1, 1, true, 7, false],
        'reindeer' => [25000, 98, 7200, 0.95, 0.65, true, 7, false],
        'donut' => [49, 20, 1200, 0.15, 0.08, false, 45, false],
        'fairy_dust' => [33, 65, 3600, 0.8, 0.25, true, 7, false],
        'saci_mischief' => [164, 25, 1500, 0.2, 0.1, false, 45, false],
        'happy_capybara' => [15000, 30, 1800, 0.950, 0.600, true, 7, false],
        'nana' => [20, 40, 2400, 0.35, 0.15, false, 45, false],
        'neymar' => [499, 75, 5400, 0.8, 0.35, true, 7, false],
        'avalanche' => [50000, 195, 86400, 1, 1, true, 7, false],
    ],
];
