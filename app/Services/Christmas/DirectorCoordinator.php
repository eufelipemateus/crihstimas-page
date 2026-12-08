<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class DirectorCoordinator implements DirectorWorkerGateway
{
    private const PROTOCOL_VERSION = 1;

    private const MAX_COMMANDS = 64;

    private const ALLOWED_OPS = [
        'receive', 'queue', 'start', 'advance', 'choose_legacy',
        'disable_presentations', 'clear',
    ];

    private const PURCHASE_SIGNALS = [
        'fairy_dust' => 'fairy_flight',
        'saci_mischief' => 'saci_heist',
        'donut' => 'donut_heist',
    ];

    public function __construct(
        private readonly DirectorCheckpointRepository $checkpoints,
        private readonly DirectorCheckpointPromoter $promoter,
    ) {}

    public function enabled(): bool
    {
        // The extracted worker covers only three signals, none of the current seven LivePix tiers.
        // Do not make an experimental checkpoint authoritative for the public scene.
        return false;
    }

    public function shadowEnabled(): bool
    {
        return (bool) config('christmas.shared_director_shadow_enabled', false);
    }

    public function latest(): ?array
    {
        return $this->enabled() ? $this->checkpoints->latest()['checkpoint'] ?? null : null;
    }

    public function acceptCheckpoint(array $checkpoint): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        return $this->promoter->store($checkpoint);
    }

    /**
     * Record only inputs already represented by the extracted Rust core.
     * The caller invokes this inside the purchase transaction; no command is
     * published or executed here.
     *
     * @param  array<string, int>  $lines
     */
    public function recordPurchaseCommands(array $lines, int $nowMs, string $user, string $purchaseKey): bool
    {
        if (! $this->enabled() && ! $this->shadowEnabled()) {
            return false;
        }
        if ($nowMs < 0) {
            throw new InvalidArgumentException('Director purchase time is outside safe limits.');
        }

        $recorded = false;
        foreach ($lines as $gift => $quantity) {
            if (! is_int($quantity) || $quantity < 1 || $quantity > 20) {
                throw new InvalidArgumentException('Director purchase quantity is outside safe limits.');
            }
            $signal = self::PURCHASE_SIGNALS[$gift] ?? null;
            if ($signal === null) {
                continue;
            }

            $inserted = DB::table('christmas_director_commands')->insertOrIgnore([
                'idempotency_key' => $purchaseKey.':'.$gift,
                'command' => json_encode([
                    'op' => 'receive',
                    'gift' => $signal,
                    'count' => $quantity,
                    'now_ms' => $nowMs,
                    'user' => $user,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'status' => 'pending',
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $recorded = $recorded || $inserted > 0;
        }

        return $recorded;
    }

    public function workerBinary(): ?string
    {
        $binary = config('christmas.director_worker_binary');

        return is_string($binary) && $binary !== '' ? $binary : null;
    }

    public function requireWorkerBinary(): string
    {
        $binary = $this->workerBinary();
        if ($binary === null || ! is_executable($binary)) {
            throw new InvalidArgumentException('Christmas director worker binary is not executable.');
        }

        return $binary;
    }

    /**
     * Run the private worker against a complete checkpoint. No database write
     * happens here; callers choose between shadow observation and persistence.
     *
     * @param  array<int, array<string, mixed>>  $commands
     */
    public function run(?array $checkpoint, array $commands): array
    {
        if (! $this->enabled() && ! $this->shadowEnabled()) {
            throw new RuntimeException('Shared director worker is disabled.');
        }
        if (count($commands) > self::MAX_COMMANDS) {
            throw new InvalidArgumentException('Too many director commands in one batch.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'a'],
        ];
        $process = proc_open([$this->requireWorkerBinary()], $descriptors, $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start Christmas director worker.');
        }

        stream_set_timeout($pipes[1], 5);
        try {
            $ready = $this->readResponse($pipes[1]);
            if (($ready['type'] ?? null) !== 'ready' || ($ready['protocol_version'] ?? null) !== self::PROTOCOL_VERSION) {
                throw new RuntimeException('Christmas director worker protocol mismatch.');
            }

            if ($checkpoint !== null) {
                $this->writeCommand($pipes[0], [
                    'op' => 'restore',
                    'protocol_version' => self::PROTOCOL_VERSION,
                    'checkpoint' => $checkpoint,
                ]);
                $this->expectAccepted($this->readResponse($pipes[1]));
            }

            foreach ($commands as $command) {
                $this->assertCommand($command);
                $command['protocol_version'] = self::PROTOCOL_VERSION;
                $this->writeCommand($pipes[0], $command);
                $this->expectAccepted($this->readResponse($pipes[1]));
            }

            $this->writeCommand($pipes[0], [
                'op' => 'snapshot',
                'protocol_version' => self::PROTOCOL_VERSION,
            ]);
            $response = $this->readResponse($pipes[1]);
            if (($response['type'] ?? null) !== 'state' || ! is_array($response['checkpoint'] ?? null)) {
                throw new RuntimeException('Christmas director worker returned an invalid checkpoint.');
            }
            $this->checkpoints->assertValid($response['checkpoint']);

            $this->writeCommand($pipes[0], [
                'op' => 'shutdown',
                'protocol_version' => self::PROTOCOL_VERSION,
            ]);
            $shutdown = $this->readResponse($pipes[1]);
            if (($shutdown['type'] ?? null) !== 'shutdown') {
                throw new RuntimeException('Christmas director worker did not shut down cleanly.');
            }

            return $response['checkpoint'];
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }

    /** @param resource $stream */
    private function readResponse($stream): array
    {
        $line = fgets($stream, 1048577);
        if ($line === false || !str_ends_with($line, "\n")) {
            throw new RuntimeException('Christmas director worker closed its output.');
        }
        $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($response) || ($response['type'] ?? null) === 'error') {
            throw new RuntimeException((string) ($response['message'] ?? 'Invalid director worker response.'));
        }

        return $response;
    }

    /** @param resource $stream */
    private function writeCommand($stream, array $command): void
    {
        $line = json_encode($command, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write to Christmas director worker.');
        }
        fflush($stream);
    }

    private function assertCommand(array $command): void
    {
        if (! is_string($command['op'] ?? null) || ! in_array($command['op'], self::ALLOWED_OPS, true)) {
            throw new InvalidArgumentException('Unsupported or missing director worker operation.');
        }
    }

    private function expectAccepted(array $response): void
    {
        if (($response['type'] ?? null) !== 'accepted'
            || ($response['protocol_version'] ?? null) !== self::PROTOCOL_VERSION) {
            throw new RuntimeException('Christmas director worker rejected the command.');
        }
    }
}
