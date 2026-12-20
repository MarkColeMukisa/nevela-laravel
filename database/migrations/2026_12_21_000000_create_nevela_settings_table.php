<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings changed in the app rather than in .env (Support\Settings): the first is what the
 * assistant and AI agents are told about the business. Who changed each last, and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nevela_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->longText('value')->nullable();
            $table->string('updated_by', 64)->nullable(); // the user's id
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nevela_settings');
    }
};
