<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apartments', function (Blueprint $table): void {
            $table->text('address')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('apartments')->whereRaw('length(address) > ?', [255])->exists()) {
            throw new RuntimeException('Cannot narrow apartment addresses without losing data.');
        }

        Schema::table('apartments', function (Blueprint $table): void {
            $table->string('address')->nullable()->change();
        });
    }
};
