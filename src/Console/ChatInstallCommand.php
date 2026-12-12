<?php

namespace Hibira\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Sets up Hibira Chat. --driver=local (customer-managed): publishes the chat
 * migration into database/migrations and sets HIBIRA_CHAT_DRIVER=local. It
 * never runs migrations; run php artisan migrate yourself.
 */
class ChatInstallCommand extends Command
{
    protected $signature = 'hibira:chat:install
        {--driver=local : local (your database) or managed (Hibira Chat API)}
        {--force : Publish the migration again even if one exists}';

    protected $description = 'Set up Hibira Chat: customer-managed (local) or managed';

    public const MIGRATION = 'create_hibira_chat_tables.php';

    public function handle(Filesystem $files): int
    {
        $driver = (string) $this->option('driver');
        if (! in_array($driver, ['local', 'managed'], true)) {
            $this->error('--driver is local or managed.');

            return self::FAILURE;
        }

        foreach (['.env', '.env.example'] as $name) {
            $path = base_path($name);
            if (! $files->exists($path)) {
                continue;
            }
            $env = $files->get($path);
            $lines = ['HIBIRA_CHAT_DRIVER' => $driver];
            if ($driver === 'managed') {
                $lines['HIBIRA_CHAT_ROUTES'] = 'true';
            }
            foreach ($lines as $key => $value) {
                if (preg_match('/^'.$key.'=.*$/m', $env)) {
                    $env = preg_replace('/^'.$key.'=.*$/m', $key.'='.$value, $env);
                } else {
                    $env = rtrim($env, "\n")."\n$key=$value\n";
                }
            }
            $files->put($path, $env);
            $this->info("Set HIBIRA_CHAT_DRIVER=$driver in $name.");
        }

        if ($driver === 'managed') {
            $this->line('Managed chat uses the Hibira Chat API: messages are stored by Hibira. Token and sign-in routes are on (HIBIRA_CHAT_ROUTES=true).');

            return self::SUCCESS;
        }

        $dir = database_path('migrations');
        $existing = $files->glob($dir.'/*_'.self::MIGRATION);
        if ($existing && ! $this->option('force')) {
            $this->info('The chat migration is already in database/migrations.');
        } else {
            $files->ensureDirectoryExists($dir);
            $target = $dir.'/'.date('Y_m_d_His').'_'.self::MIGRATION;
            $files->copy(__DIR__.'/../../database/migrations/2026_12_12_000000_'.self::MIGRATION, $target);
            $this->info('Published '.str_replace(base_path().'/', '', $target).'.');
        }

        $prefix = trim((string) config('hibira.chat.local.prefix', 'api/chat'), '/');
        $this->line('');
        $this->line('  Next:');
        $this->line('  1. <comment>php artisan migrate</comment> (adds chat_* tables to your database; nothing is changed or dropped).');
        $this->line('  2. Schedule the outbox: <comment>Schedule::command(\'hibira:chat:outbox\')->everyMinute();</comment> (retries hints Hibira did not get).');
        $this->line("  3. Your users' chat API is at <comment>/$prefix</comment> (auth: hibira.chat.local.middleware). Check it with <comment>php artisan hibira:chat:status</comment>.");
        $this->line('  4. In the browser: <comment>npm install @hibira-io/chat-ui pusher-js</comment>, then createChatClient({ baseUrl: \'/'.$prefix.'\' }).');

        return self::SUCCESS;
    }
}
