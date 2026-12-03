<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every sign-in, by every method, with how risky it looked (Security\SignIns). Its own table,
// not nevela_sessions: sessions are removed when they end, and what makes a device or a network
// "new" is every sign-in the account has had. Kept for nevela.security.suspicious.keep_days.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nevela_sign_ins')) {
            return;
        }
        Schema::create('nevela_sign_ins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('user_id')->index();
            // The sign-in it began (nevela_sessions), so it can be ended from here. Null before sessions.
            $table->uuid('session_id')->nullable()->index();
            // password, code, link, passkey, google, github, sign-up, verify.
            $table->string('method', 20);
            // The address as given, and as it is counted: IPv4 as it is, IPv6 by its /64.
            $table->string('ip_address', 45)->nullable();
            $table->string('network', 64)->nullable();
            // The browser and the system by family ("Firefox", "Windows"): an update changes the
            // full user agent every few weeks, and must not make a known device a new one.
            $table->string('browser', 40)->nullable();
            $table->string('platform', 40)->nullable();
            // The country, where something in front of the app says it (CF-IPCountry).
            $table->string('country', 2)->nullable();
            // 0 to 100, its level (low, medium, high), and the checks that added to it.
            $table->unsignedTinyInteger('score')->default(0);
            $table->string('level', 10);
            $table->json('reasons');
            // A medium or high one is told to the person (mode "on"), with a "That wasn't me" link:
            // the link's token by its hash, when they were told, and when they answered.
            $table->string('answer_hash', 64)->nullable()->unique();
            $table->timestamp('told_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nevela_sign_ins');
    }
};
