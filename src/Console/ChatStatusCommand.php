<?php

namespace Hibira\Laravel\Console;

use Hibira\Laravel\Chat\Local\Models\Conversation;
use Hibira\Laravel\Chat\Local\Outbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Health of the customer-managed chat: driver, tables, outbox backlog. */
class ChatStatusCommand extends Command
{
    protected $signature = 'hibira:chat:status {--json : Print JSON}';

    protected $description = 'Show the local chat driver health: tables, outbox backlog and dead hints';

    public function handle(Outbox $outbox): int
    {
        $driver = config('hibira.chat.driver', 'managed');
        $report = ['driver' => $driver, 'tables' => false, 'outbox' => null, 'conversations' => null, 'problems' => []];
        if ($driver !== 'local') {
            $report['problems'][] = 'HIBIRA_CHAT_DRIVER is not "local": the local chat routes are off.';
        }
        try {
            $table = (new Conversation)->getTable();
            $report['tables'] = Schema::connection((new Conversation)->getConnectionName())->hasTable($table);
            if (! $report['tables']) {
                $report['problems'][] = "Table $table is missing: run php artisan migrate.";
            } else {
                $report['outbox'] = $outbox->stats();
                $report['conversations'] = Conversation::query()->count();
                if ($report['outbox']['dead'] > 0) {
                    $report['problems'][] = $report['outbox']['dead'].' dead hints: check the Hibira credentials, then php artisan hibira:chat:outbox --retry-dead.';
                }
                if ($report['outbox']['pending'] > 1000) {
                    $report['problems'][] = 'More than 1000 hints are waiting: is hibira:chat:outbox running?';
                }
            }
        } catch (Throwable $e) {
            $report['problems'][] = 'Database: '.get_class($e);
        }
        if (! config('hibira.app_id') || ! config('hibira.key') || ! config('hibira.secret')) {
            $report['problems'][] = 'HIBIRA_APP_ID, HIBIRA_APP_KEY and HIBIRA_APP_SECRET must be set.';
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT));
        } else {
            $this->line('Driver: '.$driver);
            $this->line('Tables: '.($report['tables'] ? 'ok' : 'missing'));
            if ($report['outbox']) {
                $this->line(sprintf('Outbox: %d pending (%d retrying), %d dead', $report['outbox']['pending'], $report['outbox']['retrying'], $report['outbox']['dead']));
            }
            foreach ($report['problems'] as $p) {
                $this->warn('! '.$p);
            }
            if ($report['problems'] === []) {
                $this->info('All good.');
            }
        }

        return $report['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
