<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('analytics')->create('academy_interaction_events', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('created_at')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('route', 120);
            $table->string('kind', 12);
            $table->index(['route', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('analytics')->dropIfExists('academy_interaction_events');
    }
};
