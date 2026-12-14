<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('coaching_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coaching_id')->nullable()->constrained('coachings')->cascadeOnDelete();
            $table->unsignedBigInteger('uploader_id');
            $table->uuid('batch');
            $table->uuid('upload_id')->unique();
            $table->string('path')->unique();
            $table->string('original_name');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('received_size')->default(0);
            $table->timestamps();
            $table->index(['uploader_id', 'batch', 'coaching_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coaching_media');
    }
};
