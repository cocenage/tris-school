<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_plans', function (Blueprint $table): void {
            $table->timestamp('published_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('shift_plans')->whereNull('published_at')->exists()) {
            throw new \RuntimeException('Republish reopened shift plans before rolling back.');
        }

        Schema::table('shift_plans', function (Blueprint $table): void {
            $table->timestamp('published_at')->nullable(false)->change();
        });
    }
};
