<?php

namespace Hibira\Laravel;

use Hibira\Laravel\Ai\AgentChannel;
use Hibira\Laravel\Chat\Chat;
use Hibira\Laravel\Chat\HibiraChatChannel;
use Hibira\Laravel\Chat\Local\EloquentIdentityResolver;
use Hibira\Laravel\Chat\Local\Http\LocalChatController;
use Hibira\Laravel\Chat\Local\Http\RenderChatErrors;
use Hibira\Laravel\Chat\Local\IdentityResolver;
use Hibira\Laravel\Chat\Local\LocalChat;
use Hibira\Laravel\Chat\Local\Outbox;
use Hibira\Laravel\Chat\Local\TenantResolver;
use Hibira\Laravel\Console\ChatInstallCommand;
use Hibira\Laravel\Console\ChatOutboxCommand;
use Hibira\Laravel\Console\ChatStatusCommand;
use Hibira\Laravel\Console\CheckCommand;
use Hibira\Laravel\Console\DoctorCommand;
use Hibira\Laravel\Console\InstallCommand;
use Hibira\Laravel\Console\WaitingRoomCommand;
use Hibira\Laravel\Http\Middleware\WaitingRoom as WaitingRoomMiddleware;
use Hibira\Laravel\WaitingRooms\WaitingRooms;
use Hibira\Laravel\Http\Controllers\ChatSignInController;
use Hibira\Laravel\Http\Controllers\ChatTokenController;
use Hibira\Laravel\Http\Controllers\PushTokenController;
use Hibira\Laravel\Http\Controllers\WebhookController;
use Hibira\Laravel\Push\HibiraPushChannel;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Pusher\Pusher;
use Pusher\PushNotifications\PushNotifications;

class HibiraServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hibira.php', 'hibira');

        // BROADCAST_CONNECTION=hibira works without editing
        // config/broadcasting.php.
        if (! $this->app['config']->has('broadcasting.connections.hibira')) {
            $this->app['config']->set('broadcasting.connections.hibira', ['driver' => 'hibira']);
        }

        $this->app->singleton(Hibira::class, function ($app) {
            return new Hibira($app['config']['hibira']);
        });
        $this->app->singleton('hibira', function ($app) {
            return $app->make(Hibira::class)->realtime();
        });
        $this->app->singleton(WaitingRooms::class, function ($app) {
            return new WaitingRooms($app['config']['hibira']);
        });
        $this->app->alias(WaitingRooms::class, 'hibira.waiting-rooms');
        $this->app->singleton(Chat::class, function ($app) {
            return new Chat($app['config']['hibira']);
        });
        $this->app->alias(Chat::class, 'hibira.chat');
        if (static::localChatSupported()) {
            $this->registerLocalChat();
        }
        $this->app->singleton('hibira.push', function ($app) {
            return $app->make(Hibira::class)->push();
        });

        // Code that type-hints the Pusher SDK classes gets clients that talk
        // to Hibira, unless the app binds its own.
        if (! $this->app->bound(Pusher::class)) {
            $this->app->alias('hibira', Pusher::class);
        }
        if (class_exists(PushNotifications::class) && ! $this->app->bound(PushNotifications::class)) {
            $this->app->alias('hibira.push', PushNotifications::class);
        }
    }

    public function boot(): void
    {
        $this->afterResolving(BroadcastManager::class, function (BroadcastManager $manager) {
            $manager->extend('hibira', function ($app, array $config) {
                // A connection may override any key of config/hibira.php.
                $realtime = array_diff_key($config, ['driver' => true]) === []
                    ? $app->make('hibira')
                    : (new Hibira(array_replace($app['config']['hibira'], $config)))->realtime();

                $chunking = $app['config']['hibira.chunking'] ?? [];

                $broadcaster = new HibiraBroadcaster(
                    $realtime,
                    (string) ($config['chunk_events'] ?? $chunking['events'] ?? 'ai'),
                    (int) ($config['max_event_bytes'] ?? $chunking['max_bytes'] ?? 4096)
                );

                // extend() binds this closure to the manager, so no static:: here.
                if (HibiraServiceProvider::agentChannelsEnabled($app)) {
                    AgentChannel::register($broadcaster);
                }

                return $broadcaster;
            });
        });

        $this->afterResolving(ChannelManager::class, function (ChannelManager $channels) {
            $channels->extend('hibira-push', function ($app) {
                return $app->make(HibiraPushChannel::class);
            });
            $channels->extend('hibira-chat', function ($app) {
                return $app->make(HibiraChatChannel::class);
            });
        });

        $this->app['router']->aliasMiddleware('hibira.waiting', WaitingRoomMiddleware::class);

        $this->registerRoutes();

        if (static::localChatEnabled($this->app)) {
            $this->registerLocalChatChannels();
            if (! $this->app->routesAreCached() && filter_var($this->app['config']['hibira.chat.local.routes'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->registerLocalChatRoutes();
            }
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/hibira.php' => config_path('hibira.php')], 'hibira-config');
            $this->publishes([__DIR__.'/../stubs/echo.js' => resource_path('js/echo.js')], 'hibira-echo');
            $this->publishes([
                __DIR__.'/../database/migrations/2026_12_12_000000_create_hibira_chat_tables.php' => database_path('migrations/'.date('Y_m_d_His').'_create_hibira_chat_tables.php'),
            ], 'hibira-chat-migrations');

            $this->commands([InstallCommand::class, CheckCommand::class, DoctorCommand::class, WaitingRoomCommand::class]);
            if (static::localChatSupported()) {
                $this->commands([ChatInstallCommand::class, ChatOutboxCommand::class, ChatStatusCommand::class]);
            }
        }
    }

    /** The local (customer-managed) chat driver needs PHP 8.1 and Laravel 10 or later. */
    public static function localChatSupported(): bool
    {
        return PHP_VERSION_ID >= 80100
            && class_exists('Illuminate\\Foundation\\Application')
            && version_compare(\Illuminate\Foundation\Application::VERSION, '10.0', '>=')
            && trait_exists('Illuminate\\Database\\Eloquent\\Concerns\\HasUlids');
    }

    public static function localChatEnabled($app): bool
    {
        return static::localChatSupported() && ($app['config']['hibira.chat.driver'] ?? 'managed') === 'local';
    }

    protected function registerLocalChat(): void
    {
        $this->app->singleton(IdentityResolver::class, function ($app) {
            $local = $app['config']['hibira.chat.local'] ?? [];
            if (! empty($local['identity'])) {
                return $app->make($local['identity']);
            }

            return new EloquentIdentityResolver($local['user_model'] ?? null, $local['name_column'] ?? 'name');
        });
        $this->app->singleton(Outbox::class, function ($app) {
            return new Outbox($app, $app['config']['hibira.chat.local'] ?? []);
        });
        $this->app->singleton(LocalChat::class, function ($app) {
            $local = $app['config']['hibira.chat.local'] ?? [];
            $tenants = null;
            if (! empty($local['tenant'])) {
                $tenants = $app->make($local['tenant']);
            } elseif ($app->bound(TenantResolver::class)) {
                $tenants = $app->make(TenantResolver::class);
            }

            return new LocalChat($local, $app->make(IdentityResolver::class), $app->make(Outbox::class), $tenants);
        });
        $this->app->alias(LocalChat::class, 'hibira.chat.local');
    }

    /** Channel auth for private-chat.{id} (members) and private-chat-user.{id} (that user). */
    protected function registerLocalChatChannels(): void
    {
        $local = $this->app['config']['hibira.chat.local'] ?? [];
        $strip = function (string $prefix) {
            return preg_replace('/^(private-|presence-)/', '', $prefix);
        };
        $options = ! empty($local['guards']) ? ['guards' => (array) $local['guards']] : [];
        $register = function (BroadcastManager $manager) use ($local, $strip, $options) {
            $chat = $this->app->make(LocalChat::class);
            try {
                $manager->channel($strip($local['channel_prefix'] ?? 'private-chat.').'{conversation}', function ($user, $conversation) use ($chat) {
                    return $chat->canSubscribe($chat->actor($user), (string) $conversation);
                }, $options);
                $manager->channel($strip($local['user_channel_prefix'] ?? 'private-chat-user.').'{id}', function ($user, $id) use ($chat) {
                    return $chat->actor($user)->id === (string) $id;
                }, $options);
            } catch (\Throwable $e) {
                // No broadcaster configured yet (missing credentials): hibira:chat:status says so.
            }
        };
        $this->app->booted(function () use ($register) {
            $this->afterResolving(BroadcastManager::class, $register);
        });
    }

    protected function registerLocalChatRoutes(): void
    {
        $local = $this->app['config']['hibira.chat.local'] ?? [];
        $limits = $local['rate_limits'] ?? [];
        $by = function (Request $request) {
            return optional($request->user())->getAuthIdentifier() ?: $request->ip();
        };
        RateLimiter::for('hibira-chat', function (Request $request) use ($limits, $by) {
            return Limit::perMinute((int) ($limits['read'] ?? 240))->by('hibira-chat:'.$by($request));
        });
        RateLimiter::for('hibira-chat-send', function (Request $request) use ($limits, $by) {
            return Limit::perMinute((int) ($limits['send'] ?? 30))->by('hibira-chat-send:'.$by($request));
        });

        $prefix = trim($local['prefix'] ?? 'api/chat', '/');
        $middleware = array_merge([RenderChatErrors::class], (array) ($local['middleware'] ?? ['web', 'auth']), ['throttle:hibira-chat']);
        Route::middleware($middleware)->prefix($prefix)->name('hibira.chat.local.')->group(function () {
            $c = LocalChatController::class;
            $seq = '[0-9]+';
            Route::get('me', [$c, 'me'])->name('me');
            Route::get('conversations', [$c, 'index'])->name('conversations');
            Route::post('conversations', [$c, 'store'])->name('conversations.store');
            Route::get('conversations/{conversation}', [$c, 'show'])->name('conversations.show');
            Route::patch('conversations/{conversation}', [$c, 'update'])->name('conversations.update');
            Route::get('conversations/{conversation}/members', [$c, 'members'])->name('members');
            Route::post('conversations/{conversation}/members', [$c, 'addMember'])->name('members.store');
            Route::delete('conversations/{conversation}/members/{user}', [$c, 'removeMember'])->name('members.destroy');
            Route::get('conversations/{conversation}/messages', [$c, 'messages'])->name('messages');
            Route::post('conversations/{conversation}/messages', [$c, 'send'])->middleware('throttle:hibira-chat-send')->name('messages.store');
            Route::patch('conversations/{conversation}/messages/{seq}', [$c, 'edit'])->where('seq', $seq)->name('messages.update');
            Route::delete('conversations/{conversation}/messages/{seq}', [$c, 'destroy'])->where('seq', $seq)->name('messages.destroy');
            Route::post('conversations/{conversation}/messages/{seq}/reactions', [$c, 'react'])->where('seq', $seq)->name('reactions.store');
            Route::delete('conversations/{conversation}/messages/{seq}/reactions', [$c, 'react'])->where('seq', $seq)->name('reactions.destroy');
            Route::post('conversations/{conversation}/read', [$c, 'read'])->name('read');
            Route::post('conversations/{conversation}/typing', [$c, 'typing'])->name('typing');
            Route::get('conversations/{conversation}/search', [$c, 'search'])->name('search');
            Route::post('conversations/{conversation}/attachments', [$c, 'upload'])->middleware('throttle:hibira-chat-send')->name('attachments.store');
            Route::get('attachments/{attachment}', [$c, 'download'])->name('attachment');
        });
    }

    /** Whether to authorize the AgentChannel channels (laravel/ai installed, not turned off). */
    public static function agentChannelsEnabled($app): bool
    {
        return class_exists('Laravel\\Ai\\Ai')
            && filter_var($app['config']['hibira.ai.channels'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    /** callAfterResolving() for Laravel versions before it existed. */
    protected function afterResolving(string $abstract, callable $callback): void
    {
        $this->app->afterResolving($abstract, $callback);

        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        }
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $config = $this->app['config']['hibira'];

        if ($path = $config['push']['token_route'] ?? null) {
            Route::middleware($config['push']['token_middleware'] ?? ['web', 'auth'])
                ->get($path, PushTokenController::class)
                ->name('hibira.push.token');
        }

        $chat = $config['chat'] ?? [];
        if (filter_var($chat['routes'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $prefix = trim($chat['prefix'] ?? 'hibira/chat', '/');
            $groups = ['hibira.chat.' => $chat['middleware'] ?? ['web', 'auth']];
            // The apps sign in with their API token (Sanctum, Passport) under api/.
            if (! empty($chat['api_middleware'])) {
                $groups['hibira.chat.api.'] = $chat['api_middleware'];
            }
            foreach ($groups as $name => $middleware) {
                $path = $name === 'hibira.chat.' ? $prefix : 'api/'.$prefix;
                Route::middleware($middleware)->group(function () use ($path, $name) {
                    Route::get($path.'/token', ChatTokenController::class)->name($name.'token');
                    Route::post($path.'/user-auth', ChatSignInController::class)->name($name.'user-auth');
                });
            }
        }

        if ($path = $config['webhooks']['path'] ?? null) {
            Route::middleware($config['webhooks']['middleware'] ?? [])
                ->post($path, WebhookController::class)
                ->name('hibira.webhook');
        }
    }
}
