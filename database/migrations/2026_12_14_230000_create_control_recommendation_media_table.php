<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('control_recommendation_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('control_response_id')->constrained('control_responses')->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['control_response_id', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_recommendation_media');
    }
};
