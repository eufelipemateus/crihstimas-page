# LivePix shared web game — staging only

Ported PHP rules and SSE from microblog-backend fix/christmas-php-sse-distribution. DB is authority, Redis only distributes signed snapshots. No streaming, no coins, no public mutation route. Approved donations are applied atomically with world version. Existing approved gifts are not automatically replayed; review historical contributions before backfill. Hidden pending gifts are excluded. Already applied rewards are not reversed by moderation. Sender identity is pseudonymous per gift. Friendship gifts wait for the original global cooldown (one hour); queue capacity also defers presentation without discarding a gift.

## Staging
- Install ext-redis and ext-sodium; configure MySQL and Redis; run migrations. Use CACHE_STORE=redis.
- Run php artisan christmas:signing-key --generate on the server; use only its public output to build cristmans-game branch feat/livepix-wasm-client with CHRISTMAS_PUBLIC_KEY set and bash scripts/build-livepix-web.sh.
- Copy build/livepix-web into public/christmas-game. Never distribute the signing seed.
- Validate schema 13 and PHP/Rust parity; only then set CHRISTMAS_ENABLED, CHRISTMAS_CENTRAL_SNAPSHOT_ENABLED, CHRISTMAS_SHARED_SCENE_ENABLED and CHRISTMAS_SHARED_SCENE_EQUIVALENCE_VERIFIED true.
- Run php artisan schedule:work under supervision (single scheduler); configure HTTPS trusted proxies; test bounded SSE connections with curl -N. For single-worker local PHP use CHRISTMAS_SSE_SECONDS=0 and explicit local HTTP build/config flags.
- Test duplicate webhook, approval and reapproval, Redis failure, restarts, queue saturation, and two browsers. Do not publish before passing these tests.

Pending: Rust director shadow/qualification, capacity tests, hosting/deploy activation and real payment test. The physics checkpoint port is optional and disabled. No claim of complete parity.

## Regression checks
Run `composer install --no-scripts` then `php tests/livepix-world.php` (requires pdo_sqlite and sodium). The test forces an in-memory DB and fresh key. Run `find app config routes database/migrations tests -name '*.php' -print0 | xargs -0 -n1 php -l` before deploy. These commands still need to be executed in CI/staging.

## Recovery and historical imports
- `php artisan natal:livepix-reconcile` performs a read-only gift audit (OAuth cache may refresh). It verifies account identity, scans bounded pages and prints only counters.
- Import missing messages with `--apply --reference=...` for a known campaign reference, or `--apply --all-account-messages` only after confirming that all matching account messages belong to this campaign. Imports always remain pending moderation. Reruns do not change existing records.
- `php artisan christmas:backfill-approved` reports eligible already-approved local gifts missing commands. Explicit `--apply` queues up to 100 (adjust with --limit); rerun until empty. This intentionally grants historical gifts fresh game rewards, so review the count before applying.
- Do not run either write mode against production until campaign attribution and historical replay policy are approved. Neither command creates payments or calls LivePix write endpoints. API docs: https://docs.livepix.gg/api.

## Installing a verified web artifact (staging first)
1. Generate the server signing seed once, privately. The command without --generate prints only its public key. Store the seed outside the deployed public directory; back it up securely, never commit it or upload it to Actions.
2. In cristmans-game run the web artifact workflow on the reviewed commit with that public key (manual dispatch may require the workflow on the default branch). Download the trusted artifact and extract outside public/. The bundle includes its revision, public key, HTTPS-only build mode and SHA256SUMS.
3. On the target Laravel release, run `bash scripts/install-livepix-web.sh /path/to/extracted-artifact` for validation. The manifest detects damage, not malicious artifact replacement; verify the original workflow and revision.
4. In a planned maintenance window, run the same command with `--apply`. The installer checks the matching key, rejects insecure test builds, verifies every file, stages the bundle and preserves any previous bundle outside public/. It does not activate the game or change environment settings.
5. Before enabling flags, confirm the hosting provider supports persistent schedule:work, Redis, sodium, HTTPS proxy headers, and sufficient PHP SSE workers. Preserve .env and private seed across deployments. Current SSH workflow copies .env and calls horizon:terminate; review separately before production release. Do not merge a deployment-triggering PR until reviewed.

## Private director shadow qualification
Ported the private worker gateway, durable command outbox, checkpoint repositories and isolated observations from feat/mundo-azul-save-christmas. Run `cargo build --locked -p christmas-game-director-worker` in the companion Rust repo, then `LIVEPIX_TEST_DIRECTOR=/absolute/path/to/christmas-game-director-worker php tests/livepix-director.php` in this repo. Uses only a fresh SQLite DB and four synthetic normalized combo fixtures. For staging the optional command `christmas:director-outbox` consumes supported signals in shadow mode with CHRISTMAS_SHARED_DIRECTOR_SHADOW_ENABLED=true and CHRISTMAS_DIRECTOR_WORKER_BINARY set to the private executable. Never put the binary in public/. Current seven LivePix tiers contain none of the three supported signals (fairy_dust, saci_mischief, donut); the test deliberately uses synthetic inputs rather than changing paid tiers. Do not interpret the four-case fixture as full equivalence. Authority and promotion are explicitly blocked in code: the remaining scene types, timers, random decisions and visual parity must be migrated and verified before any switch. PHP remains authoritative.

## Readiness and capacity gate
Run `php artisan christmas:readiness --preflight` on staging before activation and `php artisan christmas:readiness` after the scheduler is running. Read-only checks verify schema, public key, artifact mode, Redis connection, flags and freshness/signature of the actual published envelope; no gift is applied. This does not replace deployment verification, capacity/load tests or a real payment. A large backlog of friendship gifts no longer blocks unrelated gifts during the global cooldown.

The CI now includes a bounded 10-reader burst against a disposable local HTTP server. For a deployed staging origin use `python3 scripts/livepix-sse-load.py https://STAGING_HOST --allow-remote-staging --clients 10`, then 50 and 100 only after reviewing capacity. Report first-state median/p95, failures and events. The script uses the actual SSE endpoint, does not bypass the per-IP rate limit, and will report HTTP 429 as a failure. No production capacity is inferred from the local single-worker, zero-duration test. For a representative sustained test, use the production-like 15-second stream setting and a separate scheduler.
