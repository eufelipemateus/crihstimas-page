<?php

namespace App\Services\Christmas;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SnapshotStream
{
    public function __construct(private readonly SnapshotRepository $repository) {}

    public function response(): StreamedResponse
    {
        $seconds = max(0, min(1800, (int) config('christmas.stream_seconds', 15)));
        $octaneLimit = (int) config('octane.max_execution_time', 30);
        if ($octaneLimit > 0) {
            $seconds = min($seconds, max(0, $octaneLimit - 2));
        }
        $heartbeat = max(1, min(30, (int) config('christmas.sse_heartbeat_seconds', 15)));
        $retry = max(1000, min(10000, (int) config('christmas.sse_retry_ms', 3000)));

        return response()->stream(function () use ($seconds, $heartbeat, $retry): void {
            $deadline = hrtime(true) + $seconds * 1_000_000_000;
            $nextHeartbeat = hrtime(true) + $heartbeat * 1_000_000_000;
            $last = null;
            $previous = null;
            $originalLimit = (int) ini_get('max_execution_time');
            // Bound this request ourselves, while restoring the worker setting.
            if ($originalLimit > 0 && $seconds + 5 > $originalLimit) {
                set_time_limit($seconds + 5);
            }

            try {
                $this->send("retry: {$retry}\n\n");
                do {
                    $record = $this->repository->latest();
                    if ($record === null) {
                        $this->send("event: unavailable\ndata: {}\n\n");

                        return;
                    }
                    if ($previous !== null && ($record['version'] < $previous['version']
                        || $record['server_ms'] < $previous['server_ms'])) {
                        $this->send("event: unavailable\ndata: {}\n\n");

                        return;
                    }
                    if ($record['id'] !== $last) {
                        $this->send("id: {$record['id']}\nevent: state\ndata: {$record['envelope']}\n\n");
                        $last = $record['id'];
                        $previous = $record;
                        $nextHeartbeat = hrtime(true) + $heartbeat * 1_000_000_000;
                    } elseif (hrtime(true) >= $nextHeartbeat) {
                        $this->send(": heartbeat\n\n");
                        $nextHeartbeat = hrtime(true) + $heartbeat * 1_000_000_000;
                    }
                    $remaining = (int) ceil(($deadline - hrtime(true)) / 1_000_000);
                    if ($seconds === 0 || $remaining <= 0 || connection_aborted()) {
                        break;
                    }
                    // Use the cursor read atomically with the latest envelope:
                    // an update racing the initial GET cannot be missed.
                    $this->repository->waitForUpdate($record['cursor'], $remaining);
                } while (! connection_aborted());

                if (! connection_aborted()) {
                    $this->send("event: reconnect\ndata: {}\n\n");
                }
            } catch (Throwable $exception) {
                report($exception);
                if (! connection_aborted()) {
                    $this->send("event: unavailable\ndata: {}\n\n");
                }
            } finally {
                try {
                    $this->repository->disconnect();
                } finally {
                    if ((int) ini_get('max_execution_time') !== $originalLimit) {
                        set_time_limit($originalLimit);
                    }
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function send(string $message): void
    {
        echo $message;
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
