<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_recurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rule', 16);
            $table->json('weekdays');
            $table->date('anchor_on');
            $table->date('generated_through');
            $table->json('template');
            $table->timestamp('stopped_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignId('task_recurrence_id')->nullable()->constrained()->nullOnDelete();
            $table->date('occurs_on')->nullable();
            $table->unique(['task_recurrence_id', 'occurs_on']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropUnique(['task_recurrence_id', 'occurs_on']);
            $table->dropConstrainedForeignId('task_recurrence_id');
            $table->dropColumn('occurs_on');
        });
        Schema::dropIfExists('task_recurrences');
    }
};
