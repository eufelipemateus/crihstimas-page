<?php

namespace App\Services\Christmas;

use App\Services\ChristmasGameService;

final class SnapshotPublisher
{
    public function __construct(
        private readonly ChristmasGameService $game,
        private readonly SnapshotSigner $signer,
        private readonly SnapshotRepository $repository,
    ) {}

    public function publish(): bool
    {
        // The row lock inside advanceSnapshot protects the simulation. Redis
        // publication happens after commit; a periodic tick repairs a missed
        // publication without applying any purchase or reward twice.
        $snapshot = $this->game->advanceSnapshot();
        $version = $snapshot['version'];
        $serverMs = $snapshot['view']['server_time_ms'];

        try {
            $latest = $this->repository->latest();
            if ($latest !== null && ($latest['version'] > $version
                || $latest['server_ms'] > $serverMs
                || ($latest['version'] === $version && $latest['server_ms'] === $serverMs))) {
                return false;
            }

            $envelope = json_encode($this->signer->envelope($snapshot), JSON_THROW_ON_ERROR);

            return $this->repository->publish($version, $serverMs, $envelope);
        } finally {
            $this->repository->disconnect();
        }
    }
}
