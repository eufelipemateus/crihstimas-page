# LivePix shared web game — staging only

Ported PHP rules and SSE from microblog-backend fix/christmas-php-sse-distribution. DB is authority, Redis only distributes signed snapshots. No streaming, no coins, no public mutation route. Approved donations are applied atomically with world version. Existing approved gifts are not automatically replayed; review historical contributions before backfill. Hidden pending gifts are excluded. Already applied rewards are not reversed by moderation. Sender identity is pseudonymous per gift. Friendship gifts wait for the original global cooldown (one hour); queue capacity also defers presentation without discarding a gift.

## Staging
- Install ext-redis and ext-sodium; configure MySQL and Redis; run migrations. Use CACHE_STORE=redis.
- Run php artisan christmas:signing-key --generate on the server; use only its public output to build cristmans-game branch feat/livepix-wasm-client with CHRISTMAS_PUBLIC_KEY set and bash scripts/build-livepix-web.sh.
- Copy build/livepix-web into public/christmas-game. Never distribute the signing seed.
- Validate schema 13 and PHP/Rust parity; only then set CHRISTMAS_ENABLED, CHRISTMAS_CENTRAL_SNAPSHOT_ENABLED, CHRISTMAS_SHARED_SCENE_ENABLED and CHRISTMAS_SHARED_SCENE_EQUIVALENCE_VERIFIED true.
- Run php artisan schedule:work under supervision (single scheduler); configure HTTPS trusted proxies; test bounded SSE connections with curl -N. For single-worker local PHP use CHRISTMAS_SSE_SECONDS=0 and explicit local HTTP build/config flags.
- Test duplicate webhook, approval and reapproval, Redis failure, restarts, queue saturation, and two browsers. Do not publish before passing these tests.

Pending: historical LivePix reconciliation, Rust director shadow/qualification, capacity tests, automated deployment of WASM, dependency/deploy cleanup and real payment test. The physics checkpoint port is optional and disabled. No claim of complete parity.

## Regression checks
Run `composer install --no-scripts` then `php tests/livepix-world.php` (requires pdo_sqlite and sodium). The test forces an in-memory DB and fresh key. Run `find app config routes database/migrations tests -name '*.php' -print0 | xargs -0 -n1 php -l` before deploy. These commands still need to be executed in CI/staging.

## Recovery and historical imports
- `php artisan natal:livepix-reconcile` performs a read-only gift audit (OAuth cache may refresh). It verifies account identity, scans bounded pages and prints only counters.
- Import missing messages with `--apply --reference=...` for a known campaign reference, or `--apply --all-account-messages` only after confirming that all matching account messages belong to this campaign. Imports always remain pending moderation. Reruns do not change existing records.
- `php artisan christmas:backfill-approved` reports eligible already-approved local gifts missing commands. Explicit `--apply` queues up to 100 (adjust with --limit); rerun until empty. This intentionally grants historical gifts fresh game rewards, so review the count before applying.
- Do not run either write mode against production until campaign attribution and historical replay policy are approved. Neither command creates payments or calls LivePix write endpoints. API docs: https://docs.livepix.gg/api.
