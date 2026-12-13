<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_form_attachment_syncs', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->unsignedBigInteger('request_id');
            $table->string('state', 24)->default('pending');
            $table->boolean('card_dirty')->default(false);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('last_error', 120)->nullable();
            $table->timestamps();
            $table->unique(['kind', 'request_id']);
            $table->index(['state', 'next_attempt_at']);
        });
        Schema::create('staff_form_attachment_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('actor_id');
            $table->text('reason');
            $table->json('before');
            $table->json('after');
            $table->timestamps();
            $table->index(['kind', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_form_attachment_changes');
        Schema::dropIfExists('staff_form_attachment_syncs');
    }
};
