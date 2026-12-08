<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PhysicsCheckpointRepository
{
    private const MAX_BODIES = 256;

    public function latest(): ?array
    {
        $row = DB::table('christmas_worlds')
            ->where('id', 1)
            ->first(['physics_checkpoint', 'physics_tick', 'physics_revision', 'physics_hash']);

        if (! $row || $row->physics_checkpoint === null) {
            return null;
        }

        $checkpoint = json_decode($row->physics_checkpoint, true, 512, JSON_THROW_ON_ERROR);

        return [
            'checkpoint' => $checkpoint,
            'tick' => (int) $row->physics_tick,
            'revision' => (int) $row->physics_revision,
            'hash' => $row->physics_hash,
        ];
    }

    /**
     * Store a checkpoint only when its revision is newer than the durable one.
     * Replaying the same revision is idempotent; a conflicting same-revision
     * hash is rejected rather than silently replacing authoritative state.
     */
    public function store(array $checkpoint): bool
    {
        $this->assertCheckpoint($checkpoint);

        return DB::transaction(function () use ($checkpoint): bool {
            $row = DB::table('christmas_worlds')->where('id', 1)->lockForUpdate()->first([
                'physics_revision', 'physics_hash',
            ]);

            if ($row === null) {
                throw new InvalidArgumentException('Christmas world missing; run migrations.');
            }

            $revision = (int) $checkpoint['revision'];
            $hash = (string) $checkpoint['state_hash'];
            $currentRevision = (int) $row->physics_revision;

            if ($revision < $currentRevision) {
                return false;
            }
            if ($revision === $currentRevision) {
                if ($row->physics_hash === null || $row->physics_hash === $hash) {
                    return true;
                }
                throw new InvalidArgumentException('Conflicting physical checkpoint revision.');
            }

            DB::table('christmas_worlds')->where('id', 1)->update([
                'physics_checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'physics_tick' => $checkpoint['tick'],
                'physics_revision' => $revision,
                'physics_hash' => $hash,
            ]);

            return true;
        }, 3);
    }

    private function assertCheckpoint(array $checkpoint): void
    {
        foreach (['protocol_version', 'tick', 'revision', 'winter_cycle', 'seed', 'state_hash'] as $field) {
            if (! array_key_exists($field, $checkpoint) || ! is_int($checkpoint[$field])) {
                throw new InvalidArgumentException("Invalid physical checkpoint field: {$field}.");
            }
        }

        if ($checkpoint['protocol_version'] !== 1
            || $checkpoint['tick'] < 0
            || $checkpoint['revision'] < 0
            || ! is_array($checkpoint['bodies'] ?? null)
            || count($checkpoint['bodies']) < 1
            || count($checkpoint['bodies']) > self::MAX_BODIES
            || ! is_array($checkpoint['contacts'] ?? null)
            || ! is_array($checkpoint['pending_events'] ?? null)
        ) {
            throw new InvalidArgumentException('Physical checkpoint is outside safe limits.');
        }
    }
}
