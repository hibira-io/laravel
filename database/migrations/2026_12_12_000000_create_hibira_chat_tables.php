<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Hibira customer-managed chat (HIBIRA_CHAT_DRIVER=local): every chat table
 * in your own database (chat-ui spec/schema.md). Only adds tables; down()
 * drops only the tables it created. Table prefix and connection come from
 * config/hibira.php (chat.local.table_prefix, chat.local.connection).
 */
return new class extends Migration
{
    public function getConnection()
    {
        return config('hibira.chat.local.connection') ?: parent::getConnection();
    }

    protected function t(string $name): string
    {
        return (config('hibira.chat.local.table_prefix') ?? 'chat_').$name;
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create($this->t('conversations'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('type', 16);
            // sha1 of the tenant and the two sorted member IDs: one direct
            // conversation per pair.
            $table->string('direct_key', 40)->nullable()->unique();
            $table->string('title')->nullable();
            $table->string('visibility', 16)->default('private');
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->unsignedBigInteger('rev')->default(0);
            $table->timestamp('last_message_at')->nullable()->index();
            $table->string('created_by', 64)->nullable();
            $table->timestamps();
        });

        $schema->create($this->t('conversation_members'), function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('conversation_id')->constrained($this->t('conversations'))->cascadeOnDelete();
            $table->string('user_id', 64);
            $table->string('role', 16)->default('member');
            $table->unsignedBigInteger('last_read_seq')->default(0);
            $table->timestamp('muted_until')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'left_at']);
        });

        $schema->create($this->t('messages'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained($this->t('conversations'))->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->unsignedBigInteger('rev');
            $table->string('sender_id', 64)->nullable();
            $table->string('kind', 16)->default('text');
            $table->text('text');
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('reply_to_seq')->nullable();
            $table->json('forwarded_from')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['conversation_id', 'seq']);
            $table->unique(['conversation_id', 'sender_id', 'client_id']);
            $table->index(['conversation_id', 'rev']);
        });

        $schema->create($this->t('reactions'), function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('message_id')->constrained($this->t('messages'))->cascadeOnDelete();
            $table->string('user_id', 64);
            $table->string('emoji', 32);
            $table->timestamp('created_at')->nullable();
            $table->unique(['message_id', 'user_id', 'emoji']);
        });

        $schema->create($this->t('attachments'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained($this->t('conversations'))->cascadeOnDelete();
            $table->foreignUlid('message_id')->nullable()->constrained($this->t('messages'))->nullOnDelete();
            $table->string('uploader_id', 64);
            $table->string('disk', 64);
            $table->string('path');
            $table->string('name');
            $table->string('mime', 128);
            $table->unsignedBigInteger('size');
            $table->timestamp('created_at')->nullable();
        });

        $schema->create($this->t('mentions'), function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('message_id')->constrained($this->t('messages'))->cascadeOnDelete();
            $table->string('user_id', 64);
            $table->unique(['message_id', 'user_id']);
            $table->index('user_id');
        });

        $schema->create($this->t('pins'), function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('conversation_id')->constrained($this->t('conversations'))->cascadeOnDelete();
            $table->foreignUlid('message_id')->constrained($this->t('messages'))->cascadeOnDelete();
            $table->string('pinned_by', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['conversation_id', 'message_id']);
        });

        $schema->create($this->t('moderations'), function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('conversation_id')->constrained($this->t('conversations'))->cascadeOnDelete();
            $table->foreignUlid('message_id')->nullable()->constrained($this->t('messages'))->nullOnDelete();
            $table->string('reporter_id', 64);
            $table->string('reason', 500)->nullable();
            $table->string('status', 16)->default('open');
            $table->timestamps();
        });

        $schema->create($this->t('blocks'), function (Blueprint $table) {
            $table->id();
            $table->string('user_id', 64);
            $table->string('blocked_id', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'blocked_id']);
        });

        $schema->create($this->t('outbox'), function (Blueprint $table) {
            $table->id();
            // Up to 100 channels, one Hibira trigger.
            $table->json('channels');
            $table->string('event', 64);
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('claimed_until')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('dead_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['published_at', 'dead_at', 'available_at']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        foreach (['outbox', 'blocks', 'moderations', 'pins', 'mentions', 'attachments', 'reactions', 'messages', 'conversation_members', 'conversations'] as $name) {
            $schema->dropIfExists($this->t($name));
        }
    }
};
