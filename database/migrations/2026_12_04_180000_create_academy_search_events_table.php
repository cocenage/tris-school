<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('analytics')->create('academy_search_events', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('created_at')->index();
            $table->string('query', 120)->nullable();
            $table->string('role', 20);
            $table->string('outcome', 16);
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('result_count');
            $table->string('top_group', 24)->nullable();
            $table->index(['outcome', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('analytics')->dropIfExists('academy_search_events');
    }
};
