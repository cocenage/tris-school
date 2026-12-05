<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'academy_onboarding_pending')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('academy_onboarding_pending')->default(false);
            });
        }

        if (! Schema::hasColumn('tasks', 'is_academy_onboarding')) {
            Schema::table('tasks', function (Blueprint $table): void {
                $table->boolean('is_academy_onboarding')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('is_academy_onboarding');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('academy_onboarding_pending');
        });
    }
};
