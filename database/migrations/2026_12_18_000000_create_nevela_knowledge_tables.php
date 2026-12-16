<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assistant's knowledge base (Assistant\Knowledge): documents staff add (policies,
 * handbooks, price lists), kept whole and in passages the assistant searches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nevela_knowledge_documents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('source', 200)->nullable(); // the file's name; null when the text was pasted
            $table->longText('text');
            $table->unsignedInteger('characters');
            $table->timestamps();
        });

        Schema::create('nevela_knowledge_passages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('nevela_knowledge_documents')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('text');
            $table->index(['document_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nevela_knowledge_passages');
        Schema::dropIfExists('nevela_knowledge_documents');
    }
};
