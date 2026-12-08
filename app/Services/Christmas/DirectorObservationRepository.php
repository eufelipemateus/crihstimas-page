<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DirectorObservationRepository
{
    public function __construct(private readonly DirectorCheckpointRepository $checkpoints) {}

    public function latestCheckpoint(): ?array
    {
        $row = DB::table('christmas_director_observations')
            ->orderByDesc('command_cursor')
            ->first(['checkpoint']);

        if ($row === null) {
            return null;
        }

        $checkpoint = json_decode($row->checkpoint, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($checkpoint)) {
            throw new InvalidArgumentException('Stored director observation is not an object.');
        }

        return $checkpoint;
    }

    public function latestApprovedCheckpoint(): ?array
    {
        $row = DB::table('christmas_director_observations')
            ->where('comparison_status', 'approved')
            ->orderByDesc('command_cursor')
            ->first(['checkpoint']);

        if ($row === null) {
            return null;
        }

        $checkpoint = json_decode($row->checkpoint, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($checkpoint)) {
            throw new InvalidArgumentException('Stored director observation is not an object.');
        }
        $this->checkpoints->assertValid($checkpoint);

        return $checkpoint;
    }

    public function store(array $checkpoint, int $firstCommandId, int $lastCommandId): void
    {
        $this->checkpoints->assertValid($checkpoint);
        $cursor = $checkpoint['command_cursor'] ?? 0;
        if (! is_int($cursor)
            || $cursor < 1
            || $firstCommandId < 1
            || $lastCommandId < $firstCommandId
            || $cursor < $lastCommandId
        ) {
            throw new InvalidArgumentException('Director observation cursor is outside safe limits.');
        }

        $existing = DB::table('christmas_director_observations')
            ->where('command_cursor', $cursor)
            ->lockForUpdate()
            ->first(['checkpoint', 'first_command_id', 'last_command_id']);
        if ($existing !== null) {
            if ($existing->checkpoint === json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                && (int) $existing->first_command_id === $firstCommandId
                && (int) $existing->last_command_id === $lastCommandId) {
                return;
            }

            throw new InvalidArgumentException('Conflicting director observation cursor.');
        }

        $now = now();
        DB::table('christmas_director_observations')->insert([
            'command_cursor' => $cursor,
            'first_command_id' => $firstCommandId,
            'last_command_id' => $lastCommandId,
            'revision' => $checkpoint['revision'],
            'state_hash' => (string) $checkpoint['state_hash'],
            'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'comparison_status' => 'not_compared',
            'comparison' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
