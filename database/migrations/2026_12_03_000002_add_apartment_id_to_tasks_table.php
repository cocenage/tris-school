<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing mobile DEV databases may already have the apartment column.
        if (Schema::hasColumn('tasks', 'apartment_id')) {
            return;
        }

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignId('apartment_id')->nullable()->constrained('apartments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('apartment_id');
        });
    }
};
