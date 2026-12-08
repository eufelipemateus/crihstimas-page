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
        throw new RuntimeException('LivePix full director parity has not been qualified; promotion is blocked.');
    }
}
