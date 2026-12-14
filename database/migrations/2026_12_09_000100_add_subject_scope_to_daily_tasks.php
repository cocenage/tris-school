<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_task_settings', function (Blueprint $table) {
            $table->json('subject_ids')->nullable();
        });
        Schema::table('shift_close_reports', function (Blueprint $table) {
            $table->json('covered_people')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shift_close_reports', fn (Blueprint $table) => $table->dropColumn('covered_people'));
        Schema::table('daily_task_settings', fn (Blueprint $table) => $table->dropColumn('subject_ids'));
    }
};
