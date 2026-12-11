<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('daily_task_settings', function (Blueprint $table) {
            $table->string('kind', 32)->primary();
            $table->boolean('enabled')->default(true);
            $table->json('assignee_ids');
            $table->string('start_time', 5)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_task_settings');
    }
};
