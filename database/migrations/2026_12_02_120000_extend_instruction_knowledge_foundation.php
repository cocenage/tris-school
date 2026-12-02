<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instructions', function (Blueprint $table): void {
            $table->string('importance', 20)->default('normal');
            $table->unsignedSmallInteger('content_schema_version')->default(1);
            $table->json('source_metadata')->nullable();
        });

        Schema::create('instruction_additional_categories', function (Blueprint $table): void {
            $table->foreignId('instruction_id')->constrained('instructions')->cascadeOnDelete();
            $table->foreignId('instruction_category_id')->constrained('instruction_categories')->cascadeOnDelete();
            $table->primary(['instruction_id', 'instruction_category_id'], 'instruction_additional_categories_pk');
            $table->index('instruction_category_id', 'instruction_additional_categories_category_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instruction_additional_categories');
        Schema::table('instructions', function (Blueprint $table): void {
            $table->dropColumn(['importance', 'content_schema_version', 'source_metadata']);
        });
    }
};
