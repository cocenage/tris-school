<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('category', 60)->nullable();
            $table->string('reminder_policy', 12)->nullable();
            $table->dateTime('reminder_at')->nullable();
            $table->dateTime('reminder_processed_at')->nullable();
            $table->index(['reminder_processed_at', 'reminder_at'], 'tasks_reminder_due_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_reminder_due_idx');
            $table->dropColumn(['category', 'reminder_policy', 'reminder_at', 'reminder_processed_at']);
        });
    }
};
