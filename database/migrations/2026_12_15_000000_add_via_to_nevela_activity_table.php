<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What a change was done through, when not by the person themselves: the name of the AI agent's
// key (Mcp\AgentKeys), so the log says "Ada, via Claude". Not part of the seal (Activity\Chain):
// the person is, and the entries sealed before this column was there stay as they were.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nevela_activity') && ! Schema::hasColumn('nevela_activity', 'via')) {
            Schema::table('nevela_activity', function (Blueprint $table) {
                $table->string('via', 80)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('nevela_activity', 'via')) {
            Schema::table('nevela_activity', function (Blueprint $table) {
                $table->dropColumn('via');
            });
        }
    }
};
