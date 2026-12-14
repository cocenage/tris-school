<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('control_draft_recommendation_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->constrained('control_response_drafts')->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_draft_recommendation_media');
    }
};
