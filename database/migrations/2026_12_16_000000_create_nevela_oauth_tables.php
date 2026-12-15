<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Connecting an AI app by signing in, rather than pasting a key (Mcp\OAuth). The apps that have
// registered themselves, and the one-time codes a person's yes is handed back as. What a code
// is exchanged for is an agent key (personal_access_tokens), so nothing here is a way in itself.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nevela_oauth_clients')) {
            Schema::create('nevela_oauth_clients', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('name', 120);
                $table->json('redirect_uris');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('created_at');
                $table->index('created_at');
            });
        }
        if (! Schema::hasTable('nevela_oauth_codes')) {
            Schema::create('nevela_oauth_codes', function (Blueprint $table) {
                $table->string('code_hash', 64)->primary();
                $table->string('client_id', 64)->index();
                $table->string('user_id');
                $table->string('redirect_uri', 1024);
                $table->string('challenge', 128);
                $table->boolean('writes')->default(false);
                $table->string('key_name', 60);
                // The key it was exchanged for: revoked if anyone tries the code again.
                $table->string('token_id')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamp('expires_at')->index();
                $table->timestamp('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nevela_oauth_codes');
        Schema::dropIfExists('nevela_oauth_clients');
    }
};
