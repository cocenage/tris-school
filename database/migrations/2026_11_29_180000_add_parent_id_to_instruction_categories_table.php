<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instruction_categories', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()
                ->constrained('instruction_categories')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('instruction_categories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
