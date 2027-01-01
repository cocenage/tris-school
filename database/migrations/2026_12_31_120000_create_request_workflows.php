<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_workflow_settings', function (Blueprint $table) {
            $table->string('kind')->primary();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('hours')->default(24);
        });
        Schema::create('request_workflows', function (Blueprint $table) {
            $table->id();
            $table->string('kind');
            $table->unsignedBigInteger('request_id');
            $table->foreignId('employee_id')->constrained('users');
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stage')->default('new');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('overdue_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->unsignedInteger('turn')->default(1);
            $table->timestamps();
            $table->unique(['kind', 'request_id']);
            $table->index(['stage', 'due_at']);
        });
        Schema::create('request_workflow_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->constrained('request_workflows')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type');
            $table->text('body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_workflow_events');
        Schema::dropIfExists('request_workflows');
        Schema::dropIfExists('request_workflow_settings');
    }
};
