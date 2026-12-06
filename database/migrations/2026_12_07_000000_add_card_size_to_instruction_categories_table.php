<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instruction_categories', function (Blueprint $table): void {
            $table->string('card_size', 16)->default('full');
        });
    }

    public function down(): void
    {
        Schema::table('instruction_categories', function (Blueprint $table): void {
            $table->dropColumn('card_size');
        });
    }
};
