<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A high-risk sign-in is asked for an emailed code before it is let in (Security\SignIns, step 13
// part 3). "asked" while it waits, or for good if the code never came; "passed" once it did. Null
// for a sign-in that was let in straight away. One that was only asked never makes its device or
// network a known one.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nevela_sign_ins') && ! Schema::hasColumn('nevela_sign_ins', 'step')) {
            Schema::table('nevela_sign_ins', function (Blueprint $table) {
                $table->string('step', 10)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('nevela_sign_ins', 'step')) {
            Schema::table('nevela_sign_ins', function (Blueprint $table) {
                $table->dropColumn('step');
            });
        }
    }
};
