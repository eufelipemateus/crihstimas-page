<?php

namespace App\Services\Christmas;

use InvalidArgumentException;
use RuntimeException;

final class DirectorShadowCheckpointPromoter
{
    public function __construct(
        private readonly DirectorObservationRepository $observations,
        private readonly DirectorCheckpointPromoter $promoter,
    ) {}

    public function promoteLatestApproved(): bool
    {
        if (! config('christmas.shared_scene_equivalence_verified', false)) {
            throw new InvalidArgumentException('Cross-runtime equivalence must be approved before shadow promotion.');
        }
        if (! config('christmas.shared_director_shadow_enabled', false)) {
            throw new InvalidArgumentException('Shadow mode must remain enabled during checkpoint promotion.');
        }
        if (config('christmas.shared_director_worker_enabled', false)) {
            throw new InvalidArgumentException('Disable the authoritative worker before promoting a shadow checkpoint.');
        }

        $checkpoint = $this->observations->latestApprovedCheckpoint();
        if ($checkpoint === null) {
            throw new RuntimeException('No approved shadow observation is available for promotion.');
        }

        return $this->promoter->store($checkpoint);
    }
}
