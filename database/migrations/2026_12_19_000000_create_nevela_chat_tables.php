<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assistant in chat apps (Chat\Chat): laravel/converse's threads, their messages, and the
 * chat accounts connected to people in the app. Converse only publishes its migrations, so
 * Nevela makes the tables, as Converse has them. An app that has published Converse's own
 * migrations already has them, and this leaves them alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('converse_threads')) {
            Schema::create('converse_threads', function (Blueprint $table) {
                $table->id();
                $table->string('bot');
                $table->string('connection');
                $table->string('external_id');
                $table->string('channel');
                $table->string('type')->nullable();
                $table->string('agent_conversation_id')->nullable();
                $table->json('pending_approvals')->nullable();
                $table->timestamp('subscribed_at')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->unique(['bot', 'connection', 'external_id']);
                $table->index(['bot', 'connection', 'channel']);
            });
        }

        if (! Schema::hasTable('converse_messages')) {
            Schema::create('converse_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
                $table->string('role');
                $table->string('status');
                $table->string('external_id')->nullable();
                $table->json('external_user')->nullable();
                $table->text('text');
                $table->string('type');
                $table->json('attachments')->nullable();
                $table->timestamp('external_sent_at', 6);
                $table->timestamp('external_edited_at', 6)->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['thread_id', 'external_id']);
                $table->index(['thread_id', 'status', 'external_sent_at']);
            });
        }

        if (! Schema::hasTable('converse_linked_accounts')) {
            Schema::create('converse_linked_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('connection');
                $table->string('external_id');
                $table->json('external_user')->nullable();
                $table->morphs('account');
                $table->timestamps();

                $table->unique(['connection', 'external_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('converse_linked_accounts');
        Schema::dropIfExists('converse_messages');
        Schema::dropIfExists('converse_threads');
    }

    /** Where Converse keeps them: CONVERSE_DB_CONNECTION, else the app's own database. */
    public function getConnection(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnection();
    }
};
