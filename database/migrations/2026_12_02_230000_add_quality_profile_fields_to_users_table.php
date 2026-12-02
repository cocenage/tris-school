<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('quality_visible')->default(true);
            $table->string('quality_name', 100)->nullable();
            $table->string('quality_specialization', 160)->nullable();
            $table->text('quality_duties')->nullable();
            $table->text('quality_bio')->nullable();
            $table->string('quality_phone', 40)->nullable();
            $table->string('quality_telegram', 64)->nullable();
            $table->unsignedInteger('quality_sort')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['quality_visible', 'quality_name', 'quality_specialization', 'quality_duties', 'quality_bio', 'quality_phone', 'quality_telegram', 'quality_sort']);
        });
    }
};
