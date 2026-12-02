<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_import_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 100);
            $table->unsignedBigInteger('message_id');
            $table->string('topic');
            $table->string('source_date')->nullable();
            $table->longText('text');
            $table->json('media');
            $table->string('archive_path');
            $table->string('status', 20)->default('pending');
            $table->foreignId('instruction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['source_key', 'message_id'], 'knowledge_import_source_message_unique');
            $table->index(['status', 'source_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_import_messages');
    }
};
