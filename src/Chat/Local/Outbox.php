<?php

namespace Hibira\Laravel\Chat\Local;

use Hibira\Laravel\Chat\Local\Models\OutboxEvent;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The transactional outbox: record() writes a hint in the caller's database
 * transaction; publishDue() sends due hints to Hibira and retries failures
 * with exponential backoff, then dead-letters them. Delivery is at least
 * once; pages handle repeats and order through seq/rev.
 *
 * delivery (hibira.chat.local.outbox.delivery):
 *   terminate  publish after the response is sent, in the same process (default)
 *   queue      dispatch PublishChatOutbox after commit (run a queue worker)
 *   worker     only php artisan hibira:chat:outbox (run it with --loop)
 * Whatever you pick, schedule `hibira:chat:outbox` every minute so failed
 * hints are retried.
 */
class Outbox
{
    /** @var Application */
    protected $app;

    /** @var array */
    protected $config;

    /** @var bool */
    protected $scheduled = false;

    public function __construct(Application $app, array $config)
    {
        $this->app = $app;
        $this->config = $config;
    }

    /** @param string[] $channels */
    public function record(array $channels, string $event, array $payload): void
    {
        $channels = array_values(array_unique($channels));
        $now = Carbon::now();
        foreach (array_chunk($channels, 100) as $chunk) {
            OutboxEvent::query()->create([
                'channels' => $chunk,
                'event' => $event,
                'payload' => $payload,
                'attempts' => 0,
                'available_at' => $now,
                'created_at' => $now,
            ]);
        }
        $this->afterCommit();
    }

    /** Ephemeral hints (typing): straight to Hibira, failures ignored. */
    public function publishNow(array $channels, string $event, array $payload): void
    {
        try {
            $this->realtime()->trigger($channels, $event, $payload);
        } catch (Throwable $e) {
            // Typing is best effort.
        }
    }

    /** Ends a removed member's connections when the app uses pusher.signin user IDs. */
    public function terminateConnections(string $userId): void
    {
        if (! filter_var($this->config['terminate_connections'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        try {
            $realtime = $this->realtime();
            if (method_exists($realtime, 'terminateUserConnections')) {
                $realtime->terminateUserConnections($userId);
            }
        } catch (Throwable $e) {
            // Channel auth and every API call already refuse the user.
        }
    }

    /**
     * Publishes due hints. Rows are claimed with a lease, so several workers
     * never send the same row at once, and a crashed worker's rows come back
     * when the lease ends.
     *
     * @return array{published: int, failed: int, dead: int}
     */
    public function publishDue(int $limit = 100): array
    {
        $out = ['published' => 0, 'failed' => 0, 'dead' => 0];
        $now = Carbon::now();
        $lease = (int) ($this->config['outbox']['lease_seconds'] ?? 30);
        $max = (int) ($this->config['outbox']['max_attempts'] ?? 12);
        $ids = $this->due($now)->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            $claimed = $this->due(Carbon::now())->whereKey($id)->update(['claimed_until' => Carbon::now()->addSeconds($lease)]);
            if ($claimed !== 1) {
                continue;
            }
            /** @var OutboxEvent $row */
            $row = OutboxEvent::query()->find($id);
            try {
                $this->realtime()->trigger($row->channels, $row->event, $row->payload);
                $row->forceFill(['published_at' => Carbon::now(), 'claimed_until' => null, 'last_error' => null])->save();
                $out['published']++;
            } catch (Throwable $e) {
                $attempts = $row->attempts + 1;
                $fields = [
                    'attempts' => $attempts,
                    'claimed_until' => null,
                    // Error class and HTTP status only: never payloads or secrets.
                    'last_error' => substr(get_class($e).($e->getCode() ? ' '.$e->getCode() : ''), 0, 500),
                ];
                if ($attempts >= $max) {
                    $fields['dead_at'] = Carbon::now();
                    $out['dead']++;
                } else {
                    $fields['available_at'] = Carbon::now()->addMilliseconds($this->backoffMs($attempts));
                    $out['failed']++;
                }
                $row->forceFill($fields)->save();
                report($e);
            }
        }

        return $out;
    }

    /** Exponential backoff: 1 s, 2 s, 4 s ... up to 5 minutes, with jitter. */
    public function backoffMs(int $attempts): int
    {
        $base = min(300000, 1000 * (2 ** max(0, $attempts - 1)));

        return $base + random_int(0, (int) ($base / 4));
    }

    /** Pending, failed-and-waiting and dead counts, for hibira:chat:status. */
    public function stats(): array
    {
        $q = function () {
            return OutboxEvent::query();
        };

        return [
            'pending' => $q()->whereNull('published_at')->whereNull('dead_at')->count(),
            'retrying' => $q()->whereNull('published_at')->whereNull('dead_at')->where('attempts', '>', 0)->count(),
            'dead' => $q()->whereNotNull('dead_at')->count(),
            'oldest_pending' => optional($q()->whereNull('published_at')->whereNull('dead_at')->min('created_at'), function ($v) {
                return (string) $v;
            }),
        ];
    }

    /** Requeues dead hints (after fixing credentials, for example). */
    public function retryDead(): int
    {
        return OutboxEvent::query()->whereNotNull('dead_at')->whereNull('published_at')
            ->update(['dead_at' => null, 'attempts' => 0, 'available_at' => Carbon::now()]);
    }

    /** Deletes published hints older than the given hours. */
    public function prune(int $hours = 24): int
    {
        return OutboxEvent::query()->whereNotNull('published_at')->where('published_at', '<', Carbon::now()->subHours($hours))->delete();
    }

    protected function due(Carbon $now)
    {
        return OutboxEvent::query()->whereNull('published_at')->whereNull('dead_at')
            ->where(function ($q) use ($now) {
                $q->whereNull('available_at')->orWhere('available_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('claimed_until')->orWhere('claimed_until', '<', $now);
            });
    }

    protected function afterCommit(): void
    {
        if ($this->scheduled) {
            return;
        }
        $delivery = $this->config['outbox']['delivery'] ?? 'terminate';
        if ($delivery === 'worker') {
            return;
        }
        $this->scheduled = true;
        $run = function () use ($delivery) {
            if ($delivery === 'queue') {
                $this->scheduled = false;
                $job = new PublishChatOutbox;
                if ($queue = $this->config['outbox']['queue'] ?? null) {
                    $job->onQueue($queue);
                }
                dispatch($job);

                return;
            }
            // After the response: the request never waits on Hibira.
            $this->app->terminating(function () {
                $this->scheduled = false;
                try {
                    $this->publishDue();
                } catch (Throwable $e) {
                    report($e);
                }
            });
            if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
                // Artisan commands and queue jobs have no response: publish now.
                $this->scheduled = false;
                $this->publishDue();
            }
        };
        $db = DB::connection($this->config['connection'] ?? null);
        if ($db->transactionLevel() > 0 && method_exists($db, 'afterCommit')) {
            $db->afterCommit($run);
        } else {
            $run();
        }
    }

    protected function realtime()
    {
        return $this->app->make('hibira');
    }
}
