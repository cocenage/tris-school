<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('control_recommendation_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('control_response_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_recommendation_drafts');
    }
};
