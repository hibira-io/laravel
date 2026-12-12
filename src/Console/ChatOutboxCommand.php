<?php

namespace Hibira\Laravel\Console;

use Hibira\Laravel\Chat\Local\Outbox;
use Illuminate\Console\Command;

/**
 * Sends the customer-managed chat's pending hints to Hibira and retries
 * failed ones. Schedule it every minute; with --loop it is a long-running
 * worker (Supervisor, Forge daemon, a container).
 */
class ChatOutboxCommand extends Command
{
    protected $signature = 'hibira:chat:outbox
        {--loop : Keep running, checking every --sleep seconds}
        {--sleep=1 : Seconds between checks with --loop}
        {--limit=100 : Hints per batch}
        {--max-time=0 : With --loop, stop after this many seconds (0: never)}
        {--retry-dead : Requeue dead-lettered hints first}
        {--prune : Delete published hints older than hibira.chat.local.outbox.prune_hours}';

    protected $description = 'Publish the local chat outbox to Hibira (customer-managed chat)';

    public function handle(Outbox $outbox): int
    {
        if ($this->option('retry-dead')) {
            $this->info('Requeued '.$outbox->retryDead().' dead hints.');
        }
        if ($this->option('prune')) {
            $this->info('Pruned '.$outbox->prune((int) config('hibira.chat.local.outbox.prune_hours', 24)).' published hints.');
        }
        $limit = max(1, (int) $this->option('limit'));
        $sleep = max(0.05, (float) $this->option('sleep'));
        $stopAt = (int) $this->option('max-time') > 0 ? microtime(true) + (int) $this->option('max-time') : null;
        do {
            $r = $outbox->publishDue($limit);
            if ($r['published'] + $r['failed'] + $r['dead'] > 0) {
                $this->line(sprintf('published %d, will retry %d, dead %d', $r['published'], $r['failed'], $r['dead']));
            }
            if (! $this->option('loop')) {
                break;
            }
            if ($r['published'] + $r['failed'] < $limit) {
                usleep((int) ($sleep * 1e6));
            }
        } while ($stopAt === null || microtime(true) < $stopAt);

        return self::SUCCESS;
    }
}
