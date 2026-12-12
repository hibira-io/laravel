<?php

namespace Hibira\Laravel\Chat\Local;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Publishes the chat outbox's due hints (delivery = queue). */
class PublishChatOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public function handle(Outbox $outbox): void
    {
        $outbox->publishDue();
    }
}
