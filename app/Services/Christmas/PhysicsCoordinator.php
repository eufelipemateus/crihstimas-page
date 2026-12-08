<?php

namespace App\Services\Christmas;

use InvalidArgumentException;
use RuntimeException;
use Illuminate\Support\Facades\Cache;

final class PhysicsCoordinator
{
    public function __construct(private readonly PhysicsCheckpointRepository $checkpoints) {}

    public function enabled(): bool
    {
        return (bool) config('christmas.shared_physics_enabled', false);
    }

    public function latest(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->checkpoints->latest()['checkpoint'] ?? null;
    }

    public function acceptCheckpoint(array $checkpoint): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $stored = $this->checkpoints->store($checkpoint);
        if ($stored) {
            Cache::store('redis')->forget('christmas:public-snapshot:v3:shared');
        }

        return $stored;
    }

    public function workerBinary(): ?string
    {
        $binary = config('christmas.physics_worker_binary');

        return is_string($binary) && $binary !== '' ? $binary : null;
    }

    public function requireWorkerBinary(): string
    {
        $binary = $this->workerBinary();
        if ($binary === null || ! is_executable($binary)) {
            throw new InvalidArgumentException('Christmas physics worker binary is not executable.');
        }

        return $binary;
    }

    /**
     * Run one bounded private worker request. The worker receives a complete
     * checkpoint, so a process restart cannot lose authoritative state.
     */
    public function advance(array $checkpoint, int $ticks): array
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Shared physics is disabled.');
        }
        if ($ticks < 1 || $ticks > 600) {
            throw new InvalidArgumentException('Physical advance is outside safe limits.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open([$this->requireWorkerBinary()], $descriptors, $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start Christmas physics worker.');
        }

        try {
            $this->readResponse($pipes[1]); // ready
            $this->writeCommand($pipes[0], ['op' => 'restore', 'checkpoint' => $checkpoint]);
            $this->expectAccepted($this->readResponse($pipes[1]));
            $this->writeCommand($pipes[0], ['op' => 'step', 'ticks' => $ticks]);
            $this->expectAccepted($this->readResponse($pipes[1]));
            $this->writeCommand($pipes[0], ['op' => 'checkpoint']);
            $response = $this->readResponse($pipes[1]);
            if (($response['type'] ?? null) !== 'checkpoint' || ! is_array($response['checkpoint'] ?? null)) {
                throw new RuntimeException('Physics worker returned an invalid checkpoint.');
            }

            $this->writeCommand($pipes[0], ['op' => 'shutdown']);
            $this->readResponse($pipes[1]);

            return $response['checkpoint'];
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    /** @param resource $stream */
    private function readResponse($stream): array
    {
        $line = fgets($stream);
        if ($line === false) {
            throw new RuntimeException('Christmas physics worker closed its output.');
        }
        $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($response) || ($response['type'] ?? null) === 'error') {
            throw new RuntimeException((string) ($response['message'] ?? 'Invalid physics worker response.'));
        }

        return $response;
    }

    /** @param resource $stream */
    private function writeCommand($stream, array $command): void
    {
        $line = json_encode($command, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write to Christmas physics worker.');
        }
        fflush($stream);
    }

    private function expectAccepted(array $response): void
    {
        if (($response['type'] ?? null) !== 'accepted') {
            throw new RuntimeException('Physics worker rejected the command.');
        }
    }
}
