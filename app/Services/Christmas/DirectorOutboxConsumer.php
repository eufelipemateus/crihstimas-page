<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DirectorOutboxConsumer
{
    private const MAX_COMMANDS = 64;

    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly DirectorWorkerGateway $coordinator,
        private readonly DirectorCheckpointRepository $checkpoints,
        private readonly DirectorObservationRepository $observations,
        private readonly DirectorCheckpointPromoter $promoter,
    ) {}

    public function consume(int $limit = self::MAX_COMMANDS): int
    {
        // LivePix intentionally allows shadow observations only until full parity.
        if (config('christmas.shared_director_worker_enabled', false)) {
            throw new InvalidArgumentException('LivePix authoritative director is not qualified.');
        }
        $workerEnabled = $this->coordinator->enabled();
        $shadowEnabled = $this->coordinator->shadowEnabled();
        if (! $workerEnabled && ! $shadowEnabled) {
            return 0;
        }
        if ($workerEnabled && $shadowEnabled) {
            throw new InvalidArgumentException('Authoritative worker and shadow mode cannot run simultaneously.');
        }
        if ($limit < 1 || $limit > self::MAX_COMMANDS) {
            throw new InvalidArgumentException('Director outbox batch size is outside safe limits.');
        }

        $failure = null;
        $processed = DB::transaction(function () use ($limit, $workerEnabled, $shadowEnabled, &$failure): int {
            $world = DB::table('christmas_worlds')
                ->where('id', 1)
                ->lockForUpdate()
                ->first(['id']);
            if ($world === null) {
                throw new InvalidArgumentException('Christmas world missing; run migrations.');
            }

            $unprocessed = DB::table('christmas_director_commands')
                ->where('status', '<>', 'processed')
                ->orderBy('id')
                ->limit($limit + 1)
                ->lockForUpdate()
                ->get();
            if ($unprocessed->isEmpty()) {
                return 0;
            }

            $rows = $unprocessed->take($limit)->values();
            foreach ($rows as $row) {
                if (! in_array($row->status, ['pending', 'failed'], true)) {
                    throw new InvalidArgumentException('Director outbox contains an unsupported command status.');
                }
                if ((int) $row->attempts >= self::MAX_ATTEMPTS) {
                    throw new RuntimeException('Director outbox is blocked by an exhausted command.');
                }
            }

            $ids = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $checkpoint = $workerEnabled
                ? $this->checkpoints->latest()['checkpoint'] ?? null
                : $this->observations->latestCheckpoint();
            if ($workerEnabled) {
                $this->assertShadowHistoryWasPromoted($checkpoint);
            }

            try {
                $commands = $rows->map(function (object $row): array {
                    $command = json_decode($row->command, true, 512, JSON_THROW_ON_ERROR);
                    if (! is_array($command)) {
                        throw new InvalidArgumentException('Director outbox command is not an object.');
                    }
                    $command['command_id'] = (int) $row->id;

                    return $command;
                })->all();
                $checkpoint = $this->coordinator->run($checkpoint, $commands);

                if ($workerEnabled) {
                    $this->promoter->store($checkpoint);
                }
                if ($shadowEnabled) {
                    $this->observations->store($checkpoint, $ids[0], $ids[array_key_last($ids)]);
                }

                DB::table('christmas_director_commands')->whereIn('id', $ids)->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                    'last_error' => null,
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);

                return count($ids);
            } catch (Throwable $exception) {
                DB::table('christmas_director_commands')->whereIn('id', $ids)->update([
                    'status' => 'failed',
                    'last_error' => substr($exception->getMessage(), 0, 2_000),
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);
                $failure = $exception;

                return 0;
            }
        }, 3);

        if ($failure !== null) {
            throw $failure;
        }

        return $processed;
    }

    private function assertShadowHistoryWasPromoted(?array $authoritativeCheckpoint): void
    {
        $shadowCheckpoint = $this->observations->latestCheckpoint();
        if ($shadowCheckpoint === null) {
            return;
        }

        $authoritativeCursor = $authoritativeCheckpoint['command_cursor'] ?? 0;
        $shadowCursor = $shadowCheckpoint['command_cursor'] ?? 0;
        if (! is_int($authoritativeCursor) || ! is_int($shadowCursor)) {
            throw new InvalidArgumentException('Director checkpoint cursor is invalid during promotion.');
        }
        if ($authoritativeCursor < $shadowCursor) {
            throw new RuntimeException('Authoritative worker is blocked until the latest shadow checkpoint is promoted.');
        }
    }
}
