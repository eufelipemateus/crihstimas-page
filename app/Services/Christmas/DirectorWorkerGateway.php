<?php

namespace App\Services\Christmas;

interface DirectorWorkerGateway
{
    public function enabled(): bool;

    public function shadowEnabled(): bool;

    /**
     * @param  array<int, array<string, mixed>>  $commands
     * @return array<string, mixed>
     */
    public function run(?array $checkpoint, array $commands): array;
}
