<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_dossier_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 32);
            $table->text('body');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['employee_id', 'kind', 'created_at'], 'dossier_employee_kind_date');
        });
        Schema::create('employee_dossier_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('record_id')->constrained('employee_dossier_records')->cascadeOnDelete();
            $table->string('path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_dossier_photos');
        Schema::dropIfExists('employee_dossier_records');
    }
};
