<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_oks_shift_days', function (Blueprint $table): void {
            $table->id();
            $table->date('work_date')->unique();
            $table->string('chat_id', 64);
            $table->string('thread_id', 64)->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('delivery_status', 20)->default('reserved')->index();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedBigInteger('count_input_user_id')->nullable();
            $table->string('count_input_district_key', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_oks_shift_districts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_day_id')->constrained('telegram_oks_shift_days')->cascadeOnDelete();
            $table->string('district_key', 20);
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            // NULL means unknown; zero means that the district has no cleanings today.
            $table->unsignedSmallInteger('cleanings_count')->nullable();
            $table->timestamps();
            $table->unique(['shift_day_id', 'district_key']);
        });

        Schema::create('telegram_oks_shift_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_district_id')->constrained('telegram_oks_shift_districts')->cascadeOnDelete();
            $table->string('event', 40);
            // Keep IDs as snapshots without foreign keys so audit history survives user deletion.
            $table->unsignedBigInteger('previous_assigned_user_id')->nullable();
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedSmallInteger('previous_cleanings_count')->nullable();
            $table->unsignedSmallInteger('cleanings_count')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('interaction_id', 128)->nullable()->unique();
            $table->unsignedBigInteger('source_telegram_message_id')->nullable();
            $table->timestamps();
            $table->index(['shift_district_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_oks_shift_changes');
        Schema::dropIfExists('telegram_oks_shift_districts');
        Schema::dropIfExists('telegram_oks_shift_days');
    }
};
