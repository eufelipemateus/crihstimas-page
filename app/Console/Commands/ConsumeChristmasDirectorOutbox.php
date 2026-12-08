<?php

namespace App\Console\Commands;

use App\Services\Christmas\DirectorOutboxConsumer;
use Illuminate\Console\Command;
use Throwable;

final class ConsumeChristmasDirectorOutbox extends Command
{
    protected $signature = 'christmas:director-outbox {--limit=64 : Maximum commands to process in one transaction}';

    protected $description = 'Process normalized Christmas director commands through the private Rust worker';

    public function handle(DirectorOutboxConsumer $consumer): int
    {
        try {
            $processed = $consumer->consume((int) $this->option('limit'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Christmas director outbox processed: {$processed} command(s).");

        return self::SUCCESS;
    }
}
