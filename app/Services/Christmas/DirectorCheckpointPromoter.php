<?php

namespace App\Services\Christmas;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DirectorCheckpointPromoter
{
    public function __construct(private readonly DirectorCheckpointRepository $checkpoints) {}

    public function store(array $checkpoint): bool
    {
        $stored = $this->checkpoints->store($checkpoint);
        if (! $stored) {
            return false;
        }

        $invalidate = function (): void {
            try {
                Cache::store('redis')->forget('christmas:public-snapshot:v3:shared');
            } catch (Throwable $exception) {
                Log::warning('Could not invalidate the shared Christmas snapshot cache.', [
                    'exception' => $exception,
                ]);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($invalidate);
        } else {
            $invalidate();
        }

        return true;
    }
}
