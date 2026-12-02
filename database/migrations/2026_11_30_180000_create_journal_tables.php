<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('journal_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event_key', 100)->unique();
            $table->string('type', 24);
            $table->string('title', 160);
            $table->text('body');
            $table->string('url', 500)->nullable();
            $table->boolean('important')->default(false);
            $table->timestamp('published_at');
            $table->index(['user_id', 'id']);
        });
        Schema::create('journal_reads', function (Blueprint $table): void {
            $table->foreignId('journal_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->primary(['journal_event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_reads');
        Schema::dropIfExists('journal_events');
    }
};
