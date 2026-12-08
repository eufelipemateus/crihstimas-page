<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Redis is a delivery cache, never the authority. Raw commands deliberately
 * apply the application's Redis prefix once, for both Predis and PhpRedis.
 */
class SnapshotRepository
{
    private const PUBLISH = <<<'LUA'
local old = redis.call('GET', KEYS[1])
if old then
    local previous = cjson.decode(old)
    local version = tonumber(ARGV[1])
    local stamp = tonumber(ARGV[2])
    if version < previous.version or stamp < previous.server_ms
        or (version == previous.version and stamp == previous.server_ms) then
        return 0
    end
end
local cursor = redis.call('XADD', KEYS[2], 'MAXLEN', '=', 128, '*', 'state', ARGV[3])
local record = cjson.encode({
    version = tonumber(ARGV[1]), server_ms = tonumber(ARGV[2]),
    id = ARGV[3], envelope = ARGV[4], cursor = cursor
})
redis.call('SET', KEYS[1], record)
redis.call('PUBLISH', KEYS[3], ARGV[3])
return 1
LUA;

    private function key(string $suffix): string
    {
        return (string) config('database.redis.options.prefix', '').'livepix:christmas:sse:'.$suffix;
    }

    private function raw(string ...$args): mixed
    {
        $client = Redis::connection('christmas_sse')->client();

        if ($client instanceof \Predis\ClientInterface) {
            return $client->executeRaw($args);
        }
        if ($client instanceof \Redis) {
            return $client->rawCommand(...$args);
        }

        throw new RuntimeException('Christmas SSE requires standalone Predis or PhpRedis.');
    }

    public function publish(int $version, int $serverMs, string $envelope): bool
    {
        return (int) $this->raw('EVAL', self::PUBLISH, '3',
            $this->key('latest'), $this->key('notifications'), $this->key('updates'),
            (string) $version, (string) $serverMs, $version.':'.$serverMs, $envelope) === 1;
    }

    public function latest(): ?array
    {
        $json = $this->raw('GET', $this->key('latest'));
        if (! is_string($json)) {
            return null;
        }
        $record = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $age = now()->getTimestampMs() - $record['server_ms'];
        $maxAge = max(2, min(60, (int) config('christmas.snapshot_max_age_seconds', 10))) * 1000;
        if ($age > $maxAge || $age < -5000) {
            return null;
        }

        return $record;
    }

    /** No consumer group: every viewer must receive the same update. */
    public function waitForUpdate(string $cursor, int $milliseconds): void
    {
        $this->raw('XREAD', 'COUNT', '1', 'BLOCK', (string) max(1, min(1000, $milliseconds)),
            'STREAMS', $this->key('notifications'), $cursor);
    }

    public function disconnect(): void
    {
        Redis::connection('christmas_sse')->disconnect();
    }
}
