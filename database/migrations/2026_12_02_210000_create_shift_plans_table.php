<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_plans', function (Blueprint $table): void {
            $table->id();
            $table->date('date')->unique();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('assignments');
            $table->json('tasks');
            $table->text('telegram_text');
            $table->timestamp('published_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_plans');
    }
};
