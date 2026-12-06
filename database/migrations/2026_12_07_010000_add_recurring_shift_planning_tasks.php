<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('recurring_key')->nullable()->unique();
            $table->string('completion_mode', 8)->default('all');
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('shift_planning_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->json('assignee_ids');
        });
        DB::table('shift_planning_settings')->insert(['id' => 1, 'enabled' => false, 'assignee_ids' => '[]']);
    }

    public function down(): void
    {
        DB::table('tasks')->where('type', 'shift_plan')->delete();
        Schema::dropIfExists('shift_planning_settings');
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropUnique(['recurring_key']);
            $table->dropConstrainedForeignId('completed_by');
            $table->dropColumn(['recurring_key', 'completion_mode']);
        });
    }
};
