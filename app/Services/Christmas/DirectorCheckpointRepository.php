<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DirectorCheckpointRepository
{
    private const MAX_PENDING = 32;

    private const MAX_PERFUME_USERS = 128;

    public function latest(): ?array
    {
        $row = DB::table('christmas_worlds')
            ->where('id', 1)
            ->first(['director_checkpoint', 'director_time_ms', 'director_revision', 'director_hash']);

        if (! $row || $row->director_checkpoint === null) {
            return null;
        }

        $checkpoint = $this->normalize(json_decode($row->director_checkpoint, true, 512, JSON_THROW_ON_ERROR));

        return [
            'checkpoint' => $checkpoint,
            'time_ms' => $row->director_time_ms === null ? null : (int) $row->director_time_ms,
            'revision' => (int) $row->director_revision,
            'hash' => $row->director_hash,
        ];
    }

    /**
     * Store only a newer revision. Replaying the same revision is idempotent;
     * a different hash or clock at that revision is a conflict.
     */
    public function store(array $checkpoint): bool
    {
        $checkpoint = $this->normalize($checkpoint);
        $this->assertValid($checkpoint);

        return DB::transaction(function () use ($checkpoint): bool {
            $row = DB::table('christmas_worlds')
                ->where('id', 1)
                ->lockForUpdate()
                ->first(['director_checkpoint', 'director_revision', 'director_hash', 'director_time_ms']);

            if ($row === null) {
                throw new InvalidArgumentException('Christmas world missing; run migrations.');
            }

            $revision = $checkpoint['revision'];
            $hash = (string) $checkpoint['state_hash'];
            $time = $checkpoint['last_time_ms'];
            $cursor = $checkpoint['command_cursor'];
            $currentRevision = (int) $row->director_revision;
            $currentCursor = 0;
            if ($row->director_checkpoint !== null) {
                $storedCheckpoint = json_decode($row->director_checkpoint, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($storedCheckpoint)) {
                    throw new InvalidArgumentException('Stored director checkpoint is not an object.');
                }
                $currentCursor = $this->normalize($storedCheckpoint)['command_cursor'];
            }

            if ($revision < $currentRevision) {
                return false;
            }
            if ($cursor < $currentCursor) {
                throw new InvalidArgumentException('Director checkpoint command cursor regressed.');
            }
            if ($revision === $currentRevision) {
                if ($row->director_hash === null) {
                    $this->persist($checkpoint, $hash, $time);

                    return true;
                }
                if ($row->director_hash === $hash
                    && $this->sameTime($row->director_time_ms, $time)
                    && $cursor === $currentCursor
                ) {
                    return true;
                }
                throw new InvalidArgumentException('Conflicting director checkpoint revision.');
            }

            $this->persist($checkpoint, $hash, $time);

            return true;
        }, 3);
    }

    private function persist(array $checkpoint, string $hash, ?int $time): void
    {
        DB::table('christmas_worlds')->where('id', 1)->update([
            'director_checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'director_time_ms' => $time,
            'director_revision' => $checkpoint['revision'],
            'director_hash' => $hash,
        ]);
    }

    public function assertValid(array $checkpoint): void
    {
        foreach (['protocol_version', 'revision', 'last_time_ms', 'state_hash', 'state'] as $field) {
            if (! array_key_exists($field, $checkpoint)) {
                throw new InvalidArgumentException("Invalid director checkpoint field: {$field}.");
            }
        }

        if ($checkpoint['protocol_version'] !== 1
            || ! is_int($checkpoint['revision'])
            || $checkpoint['revision'] < 0
            || (array_key_exists('command_cursor', $checkpoint)
                && (! is_int($checkpoint['command_cursor']) || $checkpoint['command_cursor'] < 0))
            || ($checkpoint['last_time_ms'] !== null && ! is_int($checkpoint['last_time_ms']))
            || ($checkpoint['last_time_ms'] !== null && $checkpoint['last_time_ms'] < 0)
            || ! is_int($checkpoint['state_hash'])
            || $checkpoint['state_hash'] < 0
            || ! is_array($checkpoint['state'])
        ) {
            throw new InvalidArgumentException('Director checkpoint is outside safe limits.');
        }

        $state = $checkpoint['state'];
        foreach ([
            'pending', 'active', 'last_tick_ms', 'paper_at_ms', 'donut_at_ms',
            'perfume_at_ms', 'perfumes', 'next_dance_ms', 'paused',
            'legacy_owner', 'legacy_granted', 'legacy_since_ms',
            'neymar_waiting', 'neymar_ready',
        ] as $field) {
            if (! array_key_exists($field, $state)) {
                throw new InvalidArgumentException("Invalid director state field: {$field}.");
            }
        }
        if (! is_array($state['pending'] ?? null)
            || count($state['pending']) > self::MAX_PENDING
            || ! is_array($state['perfumes'] ?? null)
            || count($state['perfumes']) > self::MAX_PERFUME_USERS
            || ! is_array($state['legacy_since_ms'])
            || count($state['legacy_since_ms']) !== 5
            || (array_key_exists('active', $state) && $state['active'] !== null && ! is_array($state['active']))
        ) {
            throw new InvalidArgumentException('Director state is outside safe limits.');
        }
    }

    /** @return array<string, mixed> */
    private function normalize(array $checkpoint): array
    {
        if (! array_key_exists('command_cursor', $checkpoint)) {
            $checkpoint['command_cursor'] = 0;
        }

        return $checkpoint;
    }

    private function sameTime(mixed $stored, ?int $incoming): bool
    {
        return ($stored === null ? null : (int) $stored) === $incoming;
    }
}
